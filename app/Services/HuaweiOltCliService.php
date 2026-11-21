<?php

namespace App\Services;

use phpseclib3\Net\SSH2;
use RuntimeException;

class HuaweiOltCliService
{
    private const PROMPT = '/[>#]\s*$/';

    public function execute(array $commands, bool $confirmPrompts = false): array
    {
        $host = trim((string) config('huawei_olt.cli.host'));
        $username = trim((string) config('huawei_olt.cli.username'));
        $password = (string) config('huawei_olt.cli.password');
        $fingerprint = trim((string) config('huawei_olt.cli.host_key_fingerprint'));
        $port = (int) config('huawei_olt.cli.port', 22);
        $timeout = max(3, (int) config('huawei_olt.cli.timeout', 10));

        if ($host === '' || $username === '' || $password === '') {
            throw new RuntimeException(
                'Set HUAWEI_OLT_CLI_HOST, HUAWEI_OLT_CLI_USERNAME, and HUAWEI_OLT_CLI_PASSWORD before provisioning.'
            );
        }

        if ($fingerprint === '') {
            throw new RuntimeException(
                'Set HUAWEI_OLT_CLI_HOST_KEY_SHA256 to the verified SSH host-key fingerprint before provisioning.'
            );
        }

        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('HUAWEI_OLT_CLI_PORT must be between 1 and 65535.');
        }

        $ssh = new SSH2($host, $port, $timeout);
        $ssh->setTimeout($timeout);

        try {
            $publicKey = $ssh->getServerPublicHostKey();
            if (! is_string($publicKey) || ! hash_equals($fingerprint, $this->fingerprint($publicKey))) {
                throw new RuntimeException('Huawei OLT SSH host-key fingerprint verification failed.');
            }

            if (! $ssh->login($username, $password)) {
                throw new RuntimeException('Huawei OLT SSH authentication failed.');
            }

            if (! $ssh->openShell()) {
                throw new RuntimeException('Unable to open the Huawei OLT CLI shell.');
            }

            $this->readUntilPrompt($ssh, false);
            $outputs = [];

            foreach ($commands as $command) {
                $ssh->write($command."\r");
                $output = $this->readUntilPrompt($ssh, $confirmPrompts);
                $this->assertCommandSucceeded($command, $output);
                $outputs[] = $output;
            }

            return $outputs;
        } finally {
            $ssh->disconnect();
        }
    }

    private function fingerprint(string $publicKey): string
    {
        $parts = preg_split('/\s+/', trim($publicKey), 3);
        $keyBlob = isset($parts[1]) ? base64_decode($parts[1], true) : false;

        if (! is_string($keyBlob) || $keyBlob === '') {
            throw new RuntimeException('Huawei OLT SSH host key could not be parsed.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $keyBlob, true)), '=');
    }

    private function readUntilPrompt(SSH2 $ssh, bool $confirmPrompts): string
    {
        $output = '';

        while (true) {
            $chunk = $ssh->read(
                '/(?:----\s*More\s*----|(?:are you sure|confirm).{0,80}(?:\?|y\/n|yes\/no).*|\{\s*<cr>\s*\|[^}]*\}\s*:|[>#]\s*$)/i',
                SSH2::READ_REGEX,
            );
            if (! is_string($chunk)) {
                throw new RuntimeException('Timed out waiting for a Huawei OLT CLI prompt.');
            }

            $output .= $chunk;

            if (preg_match('/----\s*More\s*----/i', $chunk) === 1) {
                $ssh->write(' ');

                continue;
            }

            if (preg_match('/(?:are you sure|confirm).{0,80}\?/i', $chunk) === 1) {
                if (! $confirmPrompts) {
                    throw new RuntimeException('Huawei OLT requested confirmation; the operation was not confirmed.');
                }

                $ssh->write("y\r");

                continue;
            }

            if ($this->isEnterContinuationPrompt($chunk)) {
                if (! $confirmPrompts) {
                    throw new RuntimeException('Huawei OLT requested a command continuation that was not authorized.');
                }

                $ssh->write("\r");

                continue;
            }

            return preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]/', '', $output) ?? $output;
        }
    }

    private function isEnterContinuationPrompt(string $chunk): bool
    {
        return preg_match('/\{\s*<cr>\s*\|[^}]*\}\s*:/i', $chunk) === 1;
    }

    private function assertCommandSucceeded(string $command, string $output): void
    {
        if (preg_match(
            '/(?:^|\R)\s*(?:Failure:|Error:|% ?(?:Invalid|Unknown command)|Unrecognized command|Too many parameters|Incomplete command|Wrong parameter)/i',
            $output
        ) === 1) {
            throw new RuntimeException("Huawei OLT rejected CLI command `{$command}`: ".trim($output));
        }
    }
}
