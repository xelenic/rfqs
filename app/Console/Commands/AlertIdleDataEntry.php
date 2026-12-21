<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use App\Notifications\DataEntryIdle;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('rfq:alert-idle-data-entry')]
#[Description('Alert Senior Operations when someone in Data Entry hasn\'t started anything for a while, with parts waiting')]
class AlertIdleDataEntry extends Command
{
    /**
     * Run every minute (routes/console.php). In their working time, each Data
     * Entry person who's been idle — nothing running, with parts waiting —
     * for as many working minutes as Setting::dataEntryIdleAlert() allows
     * (User::dataEntryIdleness()) gets the roles it's switched on for on
     * Settings → Notifications alerted (DataEntryIdle; Senior Operations and
     * Admin to begin with), once for each stretch they're free — save those who've
     * turned the alerts off in their preferences. Not in the time
     * they're off on a half day. Their Ready for Data Entry page counts down to
     * it, and then says it's been sent.
     */
    public function handle(): int
    {
        $now = CarbonImmutable::now();

        if (! Setting::dataEntryIdleAlert()['enabled']) {
            return self::SUCCESS;
        }

        $recipients = User::query()->receivingAlert(DataEntryIdle::ALERT)->get()
            ->filter(fn (User $recipient) => $recipient->preference('data_entry_idle_alerts'));
        $dataEntry = User::holdingRole('Data Entry')
            ->whereDoesntHave('roles', fn ($roles) => $roles->where('slug', 'admin'))
            ->get();

        foreach ($dataEntry as $person) {
            // Only in their working time — their own extra hours included.
            if (! Setting::isWorkingTime($now, $person->id)) {
                continue;
            }

            $idle = $person->dataEntryIdleness($now);

            if ($idle === null || $idle['alerted_at'] !== null || $idle['idle_seconds'] < $idle['alert_after']
                || ($idle['time_off'] !== null && Setting::isInTimeOff($idle['time_off'], $now))) {
                continue;
            }

            Notification::send(
                $recipients->reject(fn (User $recipient) => $recipient->is($person)),
                new DataEntryIdle($person, intdiv($idle['idle_seconds'], 60), $idle['waiting']),
            );

            $this->components->info("Alerted about {$person->name}: idle ".Setting::hoursLabel(intdiv($idle['idle_seconds'], 60)).'.');
        }

        return self::SUCCESS;
    }
}
