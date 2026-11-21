<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class OltMassDisconnectAlert extends Notification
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
            'status' => 'Critical',
            'device' => $this->device,
            'sensor' => "PON {$this->pon} ONU disconnections",
            'message' => sprintf(
                '%d distinct ONUs disconnected from PON %s within five minutes. Possible fiber outage. ONUs: %s',
                $count,
                $this->pon,
                implode(', ', $this->serials)
            ),
            'pon' => $this->pon,
            'onu_count' => $count,
            'serials' => $this->serials,
        ];
    }
}
