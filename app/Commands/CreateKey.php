<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Page2Pdf;
use Page2Pdf\Renderer\Credentials;

/**
 * Creates a new API key. Prints the key once (give it to the caller through a
 * password manager or secret store) and the auth.json entry, which holds only
 * the HMAC of the secret.
 */
class CreateKey extends BaseCommand
{
    protected $group       = 'page2pdf';
    protected $name        = 'page2pdf:create-key';
    protected $description = 'Creates an API key and prints its auth.json entry.';
    protected $usage       = 'page2pdf:create-key <name> [--target <regex>]... [--rate <per-minute>] [--credential-header <name>]... [--credential-cookie <name>]...';
    protected $arguments   = ['name' => 'A label for the caller, e.g. reporting-app'];
    protected $options     = [
        '--target' => 'An allowed-targets pattern for URL mode (repeat, or separate with commas)',
        '--rate'              => 'Renders per minute (default 60)',
        '--credential-header' => 'A header name URL renders may forward to the target, e.g. Authorization (repeat, or separate with commas)',
        '--credential-cookie' => 'A cookie name URL renders may forward to the target, e.g. ci_session (repeat, or separate with commas)',
    ];

    public function run(array $params)
    {
        $pepper = config(Page2Pdf::class)->pepper;
        if ($pepper === '') {
            CLI::error('PAGE2PDF_PEPPER is not set. Set it to the same value the API uses.');

            return EXIT_ERROR;
        }

        $name = $params[0] ?? CLI::prompt('Caller name', null, 'required');

        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $id       = '';
        for ($i = 0; $i < 12; $i++) {
            $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $targets = self::listOption('target');
        $headers = self::listOption('credential-header');
        $cookies = self::listOption('credential-cookie');
        foreach ([...$headers, ...$cookies] as $credentialName) {
            if (! Credentials::isToken($credentialName) || strlen($credentialName) > Credentials::MAX_HEADER_NAME) {
                CLI::error("$credentialName is not a valid header or cookie name.");

                return EXIT_ERROR;
            }
        }
        foreach ($headers as $header) {
            if (Credentials::isRefusedHeader($header)) {
                CLI::error("The $header header can never be forwarded.");

                return EXIT_ERROR;
            }
        }
        $rate = (int) (CLI::getOption('rate') ?? 60);

        $entry = [
            'id'              => $id,
            'name'            => (string) $name,
            'secretHash'      => hash_hmac('sha256', $secret, $pepper),
            'allowed-targets' => $targets,
            'rateLimit'       => $rate > 0 ? $rate : 60,
            'enabled'         => true,
        ];
        if ($headers !== [] || $cookies !== []) {
            $entry['allow-credentials']  = true;
            $entry['credential-headers'] = array_values(array_unique($headers));
            $entry['credential-cookies'] = array_values(array_unique($cookies));
        }

        CLI::write('API key (shown once; give it to the caller out of band):', 'yellow');
        CLI::write("p2p_{$id}_{$secret}");
        CLI::newLine();
        CLI::write('Add this entry to the "keys" list in auth.json:', 'yellow');
        CLI::write(json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return EXIT_SUCCESS;
    }

    /**
     * A repeatable option, also split on commas.
     *
     * @return list<string>
     */
    private static function listOption(string $name): array
    {
        $values = [];
        foreach ((array) (CLI::getOption($name) ?? []) as $value) {
            foreach (explode(',', (string) $value) as $part) {
                if (trim($part) !== '') {
                    $values[] = trim($part);
                }
            }
        }

        return $values;
    }
}
