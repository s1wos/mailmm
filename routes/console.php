<?php

use App\Services\MailboxDomainCheck;
use App\Services\PanelRefreshToken;
use Illuminate\Support\Facades\Schedule;

Schedule::command('mail:prune')->everyMinute()->withoutOverlapping(10);
Schedule::command('mail:prune-quota')->hourly()->withoutOverlapping();
Schedule::call([MailboxDomainCheck::class, 'prune'])->name('mail:prune-domain-checks')->hourly();
Schedule::command('mail:recover-forwards')->everyMinute()->withoutOverlapping(5);
Schedule::command('logs:prune')->hourly()->withoutOverlapping();
Schedule::call([PanelRefreshToken::class, 'prune'])->name('panel:prune-refresh-tokens')->hourly();
