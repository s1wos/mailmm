<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMailboxDomainRequest;
use App\Http\Requests\UpdateMailboxDomainRequest;
use App\Http\Responses\PanelResponse;
use App\Models\MailboxDomain;
use App\Services\MailboxDomainCheck;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PanelDomainController extends Controller
{
    public function store(StoreMailboxDomainRequest $request): JsonResponse|RedirectResponse
    {
        try {
            DB::transaction(fn () => MailboxDomain::create($request->validated()));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Этот домен уже подключён.']);
        }

        return $this->saved($request, 'Домен добавлен. Проверьте доставку письма в архив перед включением выдачи.');
    }

    public function update(UpdateMailboxDomainRequest $request, int $domain): JsonResponse|RedirectResponse
    {
        $updated = MailboxDomain::whereKey($domain)->update($request->validated());
        abort_unless($updated, 404);

        return $this->saved($request, 'Режим домена сохранён.');
    }

    public function check(int $domain, MailboxDomainCheck $checks): JsonResponse
    {
        $check = $checks->register(MailboxDomain::findOrFail($domain)->name);

        return response()->json($check + ['serverTime' => now()->toISOString()]);
    }

    private function saved(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return PanelResponse::redirect($request, route('panel.settings', absolute: false), $message, fn () => [
            'domains' => MailboxDomain::forSettings(),
        ]);
    }
}
