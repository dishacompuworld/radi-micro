<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\OltMassDisconnectAlert;
use App\Notifications\OltPonRecoveryAlert;
use Illuminate\Support\Facades\Log;

class OltDisconnectionMonitor
{
    private const ALERT_THRESHOLD = 5;

    private const WINDOW_SECONDS = 300;

    private array $windows = [];

    public function record(array $event): void
    {
        $device = trim((string) ($event['device'] ?? ''));
        $pon = trim((string) ($event['pon'] ?? ''));
        $serial = strtoupper(trim((string) ($event['serial'] ?? '')));
        $ont = trim((string) ($event['ont'] ?? ''));
        $identity = $serial !== '' ? $serial : ($ont !== '' ? 'ONT-' . $ont : '');

        if ($device === '' || $pon === '' || $identity === '') {
            return;
        }

        $alarm = strtolower(trim((string) ($event['alarm'] ?? '')));
        if (in_array($alarm, ['onu was connected', 'activated successfully'], true)
            || str_starts_with($alarm, 'activated successfully by ')) {
            $this->recordReconnect($device, $pon, $identity);

            return;
        }

        $isOutageEvent = $alarm === 'onu was disconnected'
            || str_starts_with($alarm, 'signals were lost')
            || str_starts_with($alarm, 'frames were lost')
            || str_starts_with($alarm, 'last down causes:');

        if (! $isOutageEvent) {
            return;
        }

        $now = now()->getTimestamp();
        $cutoff = $now - self::WINDOW_SECONDS;

        foreach ($this->windows as $key => $window) {
            if (! $window['notified'] && $window['started_at'] < $cutoff) {
                unset($this->windows[$key]);
            }
        }

        $key = $device . ':' . $pon;
        $window = $this->windows[$key] ?? null;

        if ($window === null || (! $window['notified'] && $window['started_at'] < $cutoff)) {
            $window = [
                'started_at' => $now,
                'serials' => [],
                'onts' => [],
                'ont_identities' => [],
                'recovered' => [],
                'notified' => false,
            ];
        }

        $window['serials'][$serial !== '' ? $serial : $identity] = true;
        if ($ont !== '') {
            $window['onts'][$ont] = true;
            $window['ont_identities'][$ont] = $serial !== '' ? $serial : $identity;
        }
        unset($window['recovered'][$identity]);

        if (count($window['serials']) > self::ALERT_THRESHOLD && ! $window['notified']) {
            $admins = User::role(['admin', 'super-admin'])->get();

            if ($admins->isEmpty()) {
                Log::warning('OLT mass-disconnection alert could not be delivered because no admin users were found.', [
                    'device' => $device,
                    'pon' => $pon,
                    'onu_count' => count($window['serials']),
                ]);
            } else {
                foreach ($admins as $admin) {
                    $admin->notify(new OltMassDisconnectAlert(
                        $device,
                        $pon,
                        array_keys($window['serials'])
                    ));
                }
            }

            $window['notified'] = true;
        }

        $this->windows[$key] = $window;
    }

    private function recordReconnect(string $device, string $pon, string $identity): void
    {
        $key = $device . ':' . $pon;
        $window = $this->windows[$key] ?? null;

        if ($window === null || ! $window['notified']) {
            return;
        }

        $affectedIdentity = $this->findAffectedIdentity($window, $identity);
        if ($affectedIdentity === null) {
            return;
        }

        $window['recovered'][$affectedIdentity] = true;

        if (count($window['recovered']) === count($window['serials'])) {
            $admins = User::role(['admin', 'super-admin'])->get();

            if ($admins->isEmpty()) {
                Log::warning('OLT PON-recovery notification could not be delivered because no admin users were found.', [
                    'device' => $device,
                    'pon' => $pon,
                    'onu_count' => count($window['serials']),
                ]);
            } else {
                foreach ($admins as $admin) {
                    $admin->notify(new OltPonRecoveryAlert(
                        $device,
                        $pon,
                        array_keys($window['serials'])
                    ));
                }
            }

            unset($this->windows[$key]);

            return;
        }

        $this->windows[$key] = $window;
    }

    private function findAffectedIdentity(array $window, string $identity): ?string
    {
        if (isset($window['serials'][$identity])) {
            return $identity;
        }

        if (str_starts_with($identity, 'ONT-')) {
            $ont = substr($identity, 4);
            if (isset($window['onts'][$ont])) {
                return $window['ont_identities'][$ont] ?? null;
            }
        }

        return null;
    }
}
