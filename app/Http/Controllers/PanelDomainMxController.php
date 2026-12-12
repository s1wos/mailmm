<?php

namespace App\Http\Controllers;

use App\Models\MailboxDomain;
use App\Services\MailboxMxLookup;
use Illuminate\Http\JsonResponse;

class PanelDomainMxController extends Controller
{
    public function __invoke(int $domain, MailboxMxLookup $lookup): JsonResponse
    {
        $result = $lookup->check(MailboxDomain::findOrFail($domain)->name);

        return $result === null
            ? response()->json(['code' => 'mx_lookup_failed'], 503)
            : response()->json($result);
    }
}
