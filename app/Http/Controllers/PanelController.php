<?php

namespace App\Http\Controllers;

use App\Events\MailboxAccessRevoked;
use App\Exceptions\NoIssuableDomains;
use App\Http\Requests\CreatePermanentMailboxRequest;
use App\Http\Requests\PanelArchiveRequest;
use App\Http\Requests\PanelMailboxesRequest;
use App\Http\Requests\PanelMessageRequest;
use App\Http\Responses\PanelResponse;
use App\Models\Email;
use App\Models\MailForward;
use App\Models\Message;
use App\Models\User;
use App\Services\AttachmentDownload;
use App\Services\EmailGeneratorService;
use App\Services\ForwardingRequests;
use App\Services\ForwardingRules;
use App\Services\MailboxDomainCatalog;
use App\Services\MailboxIssuance;
use App\Services\MailboxNotifications;
use App\Services\MailDashboard;
use App\Services\PanelArchivePage;
use App\Services\PanelMessages;
use App\Services\PanelRefreshToken;
use App\Services\SitePresence;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PanelController extends Controller
{
    public function __construct(
        private readonly EmailGeneratorService $generator,
        private readonly MailboxDomainCatalog $domains,
    ) {}

    public function index(Request $request, MailDashboard $dashboard): View|JsonResponse
    {
        if (! $request->user()->is_admin || $request->has('recipient')) {
            return $this->archive(app(PanelArchiveRequest::class));
        }
        if ($request->has('issued')) {
            return $this->mailboxes(app(PanelMailboxesRequest::class));
        }

        return PanelResponse::screen($request, 'dashboard', fn () => $dashboard->overview());
    }

    public function activeUsers(): JsonResponse
    {
        return response()->json(['activeUsers' => SitePresence::activeUsers()]);
    }

    public function archive(PanelArchiveRequest $request): View|JsonResponse
    {
        return PanelResponse::screen($request, 'archive', fn () => $this->inboxData($request));
    }

    private function inboxData(PanelArchiveRequest $request): array
    {
        $user = $request->user();
        $recipient = $request->validated('recipient') ?? '';

        return [
            'serverTime' => now()->toISOString(),
            'recipient' => $recipient,
            'forwarding' => ForwardingRules::forPanel($user),
        ] + PanelArchivePage::for($user, $recipient, $request->integer('page', 1, strict: true), $request->validated('cursor'),
            $user->is_admin ? 'inbox' : ($request->validated('folder') ?? 'inbox'),
            $request->validated('q') ?? '', $request->validated('search') ?? '', $request->validated('delivery'));
    }

    public function mailboxes(PanelMailboxesRequest $request): View|JsonResponse
    {
        return PanelResponse::screen($request, 'mailboxes', fn () => $this->mailboxesData($request));
    }

    public function temporaryMailboxes(Request $request): View|JsonResponse
    {
        return PanelResponse::screen($request, 'temporary-mailboxes', function () {
            $page = LengthAwarePaginator::resolveCurrentPage();
            $perPage = 12;
            $active = Email::active()->whereNull('owner_user_id')->whereNotNull('expires_at');
            $summary = (clone $active)->selectRaw('COUNT(*) AS total, MIN(expires_at) AS next_expiry_at');
            $pageRows = $active->select(['id', 'email', 'created_at', 'expires_at'])
                ->withCount(['messages' => fn (Builder $query) => $query->retained()])
                ->latest('id')->forPage($page, $perPage);

            // Keep the summary even for an empty page, and read both from the same snapshot.
            $rows = Email::query()->fromSub($summary, 'summary')
                ->leftJoinSub($pageRows, 'boxes', fn ($join) => $join->whereRaw('true'))
                ->select('boxes.*', 'summary.total', 'summary.next_expiry_at')
                ->withCasts(['next_expiry_at' => 'immutable_datetime'])->orderByDesc('boxes.id')->get();
            $totals = $rows->first();
            $mailboxes = new LengthAwarePaginator(
                $rows->whereNotNull('id')->makeHidden(['total', 'next_expiry_at']), (int) $totals->total, $perPage, $page,
                ['path' => route('panel.temporary-mailboxes', absolute: false)],
            );

            return [
                'serverTime' => now()->toISOString(),
                'nextExpiryAt' => $totals->next_expiry_at?->toISOString(),
                'mailboxes' => $this->page($mailboxes),
            ];
        });
    }

    private function mailboxesData(PanelMailboxesRequest $request): array
    {
        $issued = $request->validated('issued');
        $ticket = $request->validated('ticket');
        $mailboxes = Email::activePermanent()->latest('id')
            ->paginate(12, ['id', 'email', 'created_at'])
            ->withPath(route('panel.mailboxes', absolute: false));

        return [
            'mailboxes' => $this->page($mailboxes),
            'domains' => $this->domainOptions(),
            'request_id' => (string) Str::uuid(),
            'credentials' => $issued && $ticket !== null && ! $request->isMethod('HEAD')
                ? MailboxIssuance::read($request, (int) $issued, $ticket) : null,
        ];
    }

    private function domainOptions(): array
    {
        return array_map(fn (array $option) => $option + [
            'limit' => $this->generator->localPartLimit($option['domain']),
        ], $this->domains->options(forPanel: true));
    }

    private function page(LengthAwarePaginator $page): array
    {
        return [
            'data' => $page->items(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'prev_page_url' => $page->previousPageUrl(),
            'next_page_url' => $page->nextPageUrl(),
            'total' => $page->total(),
        ];
    }

    public function createMailbox(CreatePermanentMailboxRequest $request): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        $ticket = strtolower($data['request_id']);
        try {
            $id = DB::transaction(fn () => MailboxIssuance::issue(
                $request, $data, fn (string $password) => $this->newMailbox($data, $password),
            ));
        } catch (NoIssuableDomains|ValidationException $exception) {
            $error = $exception instanceof NoIssuableDomains
                ? ValidationException::withMessages(['domain' => 'Нет подключённых почтовых доменов.']) : $exception;
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $error->getMessage(), 'errors' => $error->errors(), 'domains' => $this->domainOptions(),
                ], 422);
            }
            throw $error;
        }

        return PanelResponse::redirect($request, route('panel.mailboxes', ['issued' => $id, 'ticket' => $ticket], false));
    }

    private function newMailbox(array $data, string $password): Email
    {
        $localPart = $data['local_part'] ?? null;
        $format = $localPart === null ? ($data['format'] ?? 'random') : 'random';
        $domain = $this->domains->forIssuance(
            $data['domain'] ?? null, $format, $localPart === null ? 1 : strlen($localPart), forPanel: true,
        );
        $addresses = $localPart === null ? $this->generator->candidates($domain->name, $format) : [$localPart.'@'.$domain->name];
        foreach ($addresses as $address) {
            try {
                return DB::transaction(function () use ($address, $password) {
                    $owner = User::create(['name' => $address, 'email' => $address, 'password' => $password]);

                    return $owner->mailbox()->create(['email' => $address]);
                });
            } catch (UniqueConstraintViolationException) {
                if ($localPart !== null) {
                    throw ValidationException::withMessages(['local_part' => 'Этот адрес уже занят.']);
                }
            }
        }

        throw ValidationException::withMessages(['local_part' => 'Не удалось подобрать свободный адрес. Укажите имя вручную или повторите попытку.']);
    }

    public function resetMailboxPassword(Request $request, int $mailbox): JsonResponse|RedirectResponse
    {
        $email = Email::activePermanent()->findOrFail($mailbox);
        $password = Str::random(32);
        $direct = $request->wantsJson() && $request->boolean('return_credentials');
        $ticket = DB::transaction(function () use ($request, $email, $password, $direct) {
            $owner = User::where('is_admin', false)->lockForUpdate()->findOrFail($email->owner_user_id);
            $lockedEmail = $owner->mailbox()->activePermanent()->lockForUpdate()->findOrFail($email->id);
            ForwardingRequests::revokeMailbox($lockedEmail, $owner->id, 'password_reset');
            $owner->password = $password;
            $owner->setRememberToken(Str::random(60));
            $owner->save();
            PanelRefreshToken::revokeAll($owner);
            $ticket = $direct ? null : MailboxIssuance::storeReset($request, $email->id, $password);
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $owner->id)->delete();
            }
            MailboxNotifications::publish(new MailboxAccessRevoked($email->id));

            return $ticket;
        });

        if ($direct) {
            return response()->json(['credentials' => ['email' => $email->email, 'password' => $password]]);
        }

        return PanelResponse::redirect($request, route('panel.mailboxes', ['issued' => $email->id, 'ticket' => $ticket], false));
    }

    public function show(PanelMessageRequest $request, int $message): View|JsonResponse
    {
        $user = $request->user();
        $letter = PanelMessages::for($user)->findOrFail($message, $request->wantsJson() ? ['*'] : ['id']);

        return PanelResponse::screen($request, 'message', fn () => $this->messageData($request, $letter));
    }

    private function messageData(PanelMessageRequest $request, Message $letter): array
    {
        $user = $request->user();
        $state = PanelMessages::folderState($user, $letter->id);
        $attachments = [];
        foreach ($letter->attachments ?? [] as $index => $file) {
            $attachments[] = ['filename' => $file['filename'], 'url' => route('panel.attachment', [$letter->id, $index], false)];
        }

        return $state + [
            'serverTime' => now()->toISOString(),
            'letter' => $letter->panelSummary() + [
                'body_text' => $letter->readableBody(),
                'html_preview' => $letter->htmlPreview(),
                'attachments' => $attachments,
                'forwarding' => ForwardingRequests::availability($letter),
            ],
            'forwards' => MailForward::where('message_id', $letter->id)->visibleTo($user)
                ->latest()->latest('id')->limit(10)->get()->map(fn (MailForward $forward) => $forward->panelData()),
            'backUrl' => $this->messageBackUrl($request, isset($state['mailbox_id'])),
        ];
    }

    private function messageBackUrl(PanelMessageRequest $request, bool $hasMailbox): string
    {
        $admin = $request->user()->is_admin;
        if ($admin && $request->query('from') === 'overview') {
            return route('panel.index', absolute: false);
        }

        $filters = $request->validated();
        $parameters = [];
        if ($admin) {
            if (($filters['recipient'] ?? '') !== '') {
                $parameters['recipient'] = $filters['recipient'];
            } elseif (isset($filters['search'])) {
                $parameters['search'] = $filters['search'];
            }
            if (isset($filters['delivery'])) {
                $parameters['delivery'] = $filters['delivery'];
            }
        } elseif (($filters['folder'] ?? null) === 'trash') {
            $parameters['folder'] = 'trash';
        } elseif ($hasMailbox && config('mailbox.search_enabled') && ($search = trim($filters['q'] ?? '')) !== '') {
            $parameters['q'] = $search;
        }
        $page = $request->integer('page');
        if ($page > 1) {
            $parameters['page'] = $page;
        }
        if (isset($filters['cursor'])) {
            $parameters['cursor'] = $filters['cursor'];
        }

        return route($admin ? 'panel.archive' : 'panel.index', $parameters, false);
    }

    public function attachment(Request $request, int $message, int $index, AttachmentDownload $download): Response
    {
        return $download->forMessage($request, PanelMessages::for($request->user())->findOrFail($message), $index);
    }
}
