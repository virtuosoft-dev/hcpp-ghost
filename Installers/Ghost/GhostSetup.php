<?php

declare(strict_types=1);

namespace Hestia\WebApp\Installers\Ghost;

use Hestia\WebApp\BaseSetup;
use Hestia\WebApp\InstallationTarget\InstallationTarget;
use RuntimeException;

class GhostSetup extends BaseSetup {
    /**
     * Ghost 6.84.2+ requires at least Node.js 22.24.0, 24.24.0 or 26.15.1.
     */
    private const NODE_MINIMUMS = [
        '22' => '22.24.0',
        '24' => '24.24.0',
        '26' => '26.15.1',
    ];

    private const NODE_LABELS = [
        '22' => 'v22 - Jod (LTS)',
        '24' => 'v24 - Krypton (LTS)',
        '26' => 'v26 - LTS',
    ];

    protected array $info = [
        "name" => "Ghost",
        "group" => "cms",
        "version" => "latest",
        "thumbnail" => "ghost-thumb.png",
    ];

    protected array $config = [
        "form" => [
            "ghost_email" => [
                "type" => "text",
                "value" => "",
                "placeholder" => "john@example.com",
                "label" => "Ghost Admin Email",
            ],
            "ghost_folder" => [
                "type" => "text",
                "value" => "",
                "placeholder" => "/",
                "label" => "Install Directory",
            ],
            "nodeJS_version" => [
                "type" => "select",
                "value" => "v24",
                "label" => "NodeJS Version",
                "options" => [],
            ],
        ],
        "database" => true,
        "resources" => [],
        "server" => [
            "nginx" => [],
            "php" => [
                "supported" => ["8.1", "8.2", "8.3", "8.4", "8.5"],
            ],
        ],
    ];

    /**
     * Offer the installed Ghost-compatible NodeJS majors; default to the highest.
     */
    public function getConfig(string $section = ''): mixed {
        $config = parent::getConfig($section);

        if ($section !== '' && $section !== 'form') {
            return $config;
        }

        $form = $section === '' ? $config['form'] : $config;
        $installed = [];
        foreach (self::NODE_MINIMUMS as $major => $minimum) {
            $major = (string) $major;
            $version = self::find_installed_node_version($major);
            if ($version !== '' && version_compare($version, $minimum, '>=')) {
                $installed["v$major"] = self::NODE_LABELS[$major];
            }
        }
        ksort($installed, SORT_STRING);
        $form['nodeJS_version']['options'] = $installed;
        if (!empty($installed)) {
            $form['nodeJS_version']['value'] = (string) array_key_last($installed);
        }

        if ($section === '') {
            $config['form'] = $form;
            return $config;
        }
        return $form;
    }

    private static function find_installed_node_version(string $major): string {
        $nodes = glob("/opt/nvm/versions/node/v$major.*", GLOB_ONLYDIR) ?: [];
        $best = '';
        foreach ($nodes as $node) {
            $version = ltrim(basename($node), 'v');
            if (preg_match('/^\d+\.\d+\.\d+$/', $version) && version_compare($version, $best, '>')) {
                $best = $version;
            }
        }
        return $best;
    }

    /**
     * Find the side-by-side MySQL 8 host registered by hcpp-mysql8.
     */
    private static function mysql8_host(): string {
        $lines = @file('/usr/local/hestia/conf/mysql.conf', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return '';
        }
        foreach ($lines as $line) {
            if (!preg_match("/HOST='([^']+)'/", $line, $host)) {
                continue;
            }
            $port = 3306;
            if (preg_match("/PORT='(\d+)'/", $line, $match)) {
                $port = (int) $match[1];
            }
            if ($port !== 3306) {
                return $host[1];
            }
        }
        return '';
    }

    protected function setupApplication(InstallationTarget $target, array $options): void {
        global $hcpp;

        $email = trim((string) ($options['ghost_email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid Ghost administrator email is required.');
        }

        $folder = trim((string) ($options['ghost_folder'] ?? '/'));
        if ($folder === '') {
            $folder = '/';
        }
        if ($folder[0] !== '/') {
            $folder = '/' . $folder;
        }
        if (strpos($folder, '..') !== false) {
            throw new RuntimeException('The install directory may not contain "..".');
        }
        $folder = '/' . trim((string) preg_replace('#/+#', '/', $folder), '/');
        if ($folder === '/') {
            $folder = '/';
        }

        // Ghost 6.x requires NodeJS 22.24.0, 24.24.0 or 26.15.1+
        $selected = (string) ($options['nodeJS_version'] ?? '');
        $major = (string) preg_replace('/\D+/', '', $selected);
        if (!isset(self::NODE_MINIMUMS[$major])) {
            throw new RuntimeException('Select a supported NodeJS version.');
        }
        $nodeVersion = self::find_installed_node_version($major);
        if (
            $nodeVersion === '' ||
            version_compare($nodeVersion, self::NODE_MINIMUMS[$major], '<')
        ) {
            throw new RuntimeException(
                "NodeJS v$major " . self::NODE_MINIMUMS[$major] . "+ is required by Ghost and is not installed.",
            );
        }

        // Ghost requires a dedicated MySQL 8 database, never MariaDB or SQLite
        $database = $target->database;
        if (!$database->createDatabase || $database->name === '' || $database->user === '') {
            throw new RuntimeException('Ghost requires a new database; leave database creation enabled.');
        }
        $mysql8 = self::mysql8_host();
        if ($mysql8 === '') {
            throw new RuntimeException('No MySQL 8 database host is registered. Install the hcpp-mysql8 plugin first.');
        }
        if ($database->host !== $mysql8) {
            throw new RuntimeException("Ghost requires MySQL 8. Select the MySQL 8 database host ($mysql8).");
        }

        $options['user'] = $this->appcontext->user();
        $options['domain'] = $target->domain->domainName;
        $options['ghost_folder'] = $folder;
        $options['ghost_email'] = $email;
        $options['node_version'] = 'v' . $nodeVersion;
        $options['database_host'] = $database->host;
        $options['database_name'] = $database->name;
        $options['database_user'] = $database->user;
        $options['database_password'] = $database->password;

        $result = trim(
            (string) $hcpp->run(
                'v-invoke-plugin ghost_setup ' . escapeshellarg(json_encode($options)),
            ),
        );
        if (preg_match('/^ERROR:\s*(.*)$/m', $result, $matches)) {
            throw new RuntimeException($matches[1]);
        }
        if (strpos($result, 'OK:') === false) {
            throw new RuntimeException('Ghost setup failed: ' . $result);
        }
    }
}
