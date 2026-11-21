<?php

namespace Tests\Feature;

use App\Console\Commands\OltDisconnectionMonitor;
use App\Console\Commands\OltListenCommand;
use App\Models\User;
use App\Notifications\OltMassDisconnectAlert;
use App\Notifications\OltPonRecoveryAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OltMassDisconnectAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_notifies_admins_after_six_distinct_onus_disconnect_from_the_same_pon(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $monitor = new OltDisconnectionMonitor;

        foreach (range(1, 5) as $number) {
            $monitor->record($this->disconnectionEvent('ONU-' . $number, (string) $number));
        }

        Notification::assertNothingSent();

        $monitor->record($this->disconnectionEvent('ONU-6', '6'));

        Notification::assertSentTo($admin, OltMassDisconnectAlert::class, function ($notification, $channels): bool {
            $data = $notification->toArray(null);

            return $channels === ['database']
                && $data['pon'] === '6'
                && $data['onu_count'] === 6;
        });
    }

    public function test_it_sends_recovery_after_all_affected_onus_reconnect_by_ont_number(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $monitor = new OltDisconnectionMonitor;

        foreach (range(1, 6) as $number) {
            $monitor->record($this->disconnectionEvent('ONU-' . $number, (string) $number));
        }

        foreach (range(1, 5) as $number) {
            $monitor->record($this->connectionEvent((string) $number));
        }

        Notification::assertNotSentTo($admin, OltPonRecoveryAlert::class);

        $monitor->record($this->connectionEvent('6'));

        Notification::assertSentTo($admin, OltPonRecoveryAlert::class, function ($notification, $channels): bool {
            $data = $notification->toArray(null);

            return $channels === ['database']
                && $data['status'] === 'Up'
                && $data['pon'] === '6'
                && $data['onu_count'] === 6;
        });
    }

    public function test_it_generates_loss_and_recovery_notifications_from_olt_log_events(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $monitor = new OltDisconnectionMonitor;

        foreach (range(1, 6) as $number) {
            $event = $this->parseOltLog(sprintf(
                '<134>2026-10-28 12:18:14 DS-P7001-08_9CB9FA 66704 ONU (SN ONU-%04d) %d in PON 6 was disconnected.',
                $number,
                $number
            ));

            $this->assertTrue($event['matched']);
            $monitor->record($event);
        }

        Notification::assertSentTo($admin, OltMassDisconnectAlert::class);

        foreach (range(1, 6) as $number) {
            $event = $this->parseOltLog(sprintf(
                '<134>2026-10-28 12:20:14 DS-P7001-08_9CB9FA 66706 ONU %d in PON 6 was activated successfully by rajesh on web (103.49.242.198).',
                $number
            ));

            $this->assertTrue($event['matched']);
            $monitor->record($event);
        }

        Notification::assertSentTo($admin, OltPonRecoveryAlert::class);
    }

    public function test_it_notifies_admins_for_six_distinct_onus_with_signal_or_frame_loss_logs(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $monitor = new OltDisconnectionMonitor;

        foreach (range(1, 6) as $number) {
            $loss = $number % 2 === 0 ? 'Frames were lost' : 'Signals were lost';
            $payload = sprintf(
                '<134>2026-10-28 12:18:13 DS-P7001-08_9CB9FA 66706 %s for ONU (SN ONU-%04d) %d in PON 6.',
                $loss,
                $number,
                $number
            );
            $event = $this->parseOltLog($payload);

            $this->assertTrue($event['matched']);
            $monitor->record($event);
        }

        Notification::assertSentTo($admin, OltMassDisconnectAlert::class, function ($notification): bool {
            $data = $notification->toArray(null);

            return $data['pon'] === '6'
                && $data['onu_count'] === 6;
        });
    }

    public function test_it_does_not_combine_disconnections_from_different_pons(): void
    {
        Notification::fake();

        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
        $monitor = new OltDisconnectionMonitor;

        foreach (range(1, 3) as $number) {
            $monitor->record($this->disconnectionEvent('PON-6-ONU-' . $number, (string) $number, '6'));
            $monitor->record($this->disconnectionEvent('PON-7-ONU-' . $number, (string) $number, '7'));
        }

        Notification::assertNothingSent();
    }

    private function disconnectionEvent(string $serial, string $ont, string $pon = '6'): array
    {
        return [
            'alarm' => 'ONU was disconnected',
            'device' => 'OLT-1',
            'pon' => $pon,
            'serial' => $serial,
            'ont' => $ont,
        ];
    }

    private function connectionEvent(string $ont, string $pon = '6'): array
    {
        return [
            'alarm' => 'activated successfully by operator',
            'device' => 'OLT-1',
            'pon' => $pon,
            'serial' => '',
            'ont' => $ont,
        ];
    }

    private function parseOltLog(string $payload): array
    {
        $command = new OltListenCommand;
        $parser = new \ReflectionMethod($command, 'parseOltLog');

        return $parser->invoke($command, $payload);
    }
}
