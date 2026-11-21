<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class OltPonRecoveryAlert extends Notification
{
    public function __construct(
        private readonly string $device,
        private readonly string $pon,
        private readonly array $serials
    ) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $count = count($this->serials);

        return [
            'status' => 'Up',
            'device' => $this->device,
            'sensor' => "PON {$this->pon} recovery",
            'message' => sprintf(
                'PON %s is back up. All %d ONUs affected by the outage have reconnected: %s',
                $this->pon,
                $count,
                implode(', ', $this->serials)
            ),
            'pon' => $this->pon,
            'onu_count' => $count,
            'serials' => $this->serials,
        ];
    }
}
