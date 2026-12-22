<?php
/**
 * Extend the HestiaCP Pluginable object with our Ghost object for
 * allocating Ghost instances.
 *
 * @author Virtuosoft/Stephen J. Carnam
 * @license AGPL-3.0, for other licensing options contact support@virtuosoft.com
 * @link https://github.com/virtuosoft-dev/hcpp-ghost
 *
 */

if ( ! class_exists( 'Ghost') ) {
    class Ghost extends HCPP_Hooks {

        // Ghost 6.84.2+ requires at least Node.js 22.24.0, 24.24.0 or 26.15.1
        public $supported = ['22', '24', '26'];
        private const NODE_MINIMUMS = [
            '22' => '22.24.0',
            '24' => '24.24.0',
            '26' => '26.15.1',
        ];

        public function __construct() {
            parent::__construct();
            global $hcpp;
            $hcpp->add_action( 'nodeapp_autoupdate', [ $this, 'nodeapp_autoupdate' ] );
        }

        /**
         * Locate the side-by-side MySQL 8 host registered by hcpp-mysql8.
         * Returns [ 'host' => ..., 'port' => ... ] or null.
         */
        private static function mysql8_info() {
            global $hcpp;
            if ( isset( $hcpp ) && isset( $hcpp->mysql8 ) && method_exists( $hcpp->mysql8, 'get_host_info' ) ) {
                return $hcpp->mysql8->get_host_info();
            }
            $lines = @file( '/usr/local/hestia/conf/mysql.conf', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
            if ( ! is_array( $lines ) ) return null;
            foreach ( $lines as $line ) {
                if ( ! preg_match( "/HOST='([^']+)'/", $line, $host ) ) continue;
                $port = 3306;
                if ( preg_match( "/PORT='(\d+)'/", $line, $match ) ) $port = (int) $match[1];
                if ( $port !== 3306 ) return [ 'host' => $host[1], 'port' => $port ];
            }
            return null;
        }

        /**
         * Highest installed NodeJS version for a major, e.g. "v24.24.0".
         */
        private static function installed_node_version( $major ) {
            $nodes = glob( "/opt/nvm/versions/node/v$major.*", GLOB_ONLYDIR );
            if ( empty( $nodes ) ) return '';
            $best = '';
            foreach ( $nodes as $node ) {
                $version = ltrim( basename( $node ), 'v' );
                if ( preg_match( '/^\d+\.\d+\.\d+$/', $version ) && version_compare( $version, $best, '>' ) ) {
                    $best = $version;
                }
            }
            return $best === '' ? '' : 'v' . $best;
        }

        /**
         * Highest installed, Ghost-compatible NodeJS major (e.g. "24").
         */
        private function default_nodejs_major() {
            $best = '';
            foreach ( array_reverse( $this->supported ) as $major ) {
                $version = self::installed_node_version( $major );
                if ( $version === '' ) continue;
                $minimum = self::NODE_MINIMUMS[ $major ] ?? '0';
                if ( version_compare( ltrim( $version, 'v' ), $minimum, '>=' ) ) return $major;
            }
            return $best;
        }

        private function insert_after_heading( $xpath, $html ) {
            global $hcpp;
            if ( $html === '' ) return;
            $headings = $xpath->query( '//div[contains(@class, "form-container")]/h1' );
            if ( $headings->length == 0 ) {
                $hcpp->insert_html( $xpath, '//div[contains(@class, "form-container")]', $html, true );
                return;
            }
            $temp = new DOMDocument();
            libxml_use_internal_errors( true );
            $temp->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
            libxml_clear_errors();
            $anchor = $headings->item( 0 );
            $parent = $anchor->parentNode;
            foreach ( $temp->documentElement->childNodes as $child ) {
                $parent->insertBefore( $xpath->document->importNode( $child, true ), $anchor->nextSibling );
            }
        }

        /**
         * Customize Ghost install screen
         */
        public function hcpp_add_webapp_xpath( $xpath ) {
            if ( ! ( isset( $_GET['app'] ) && $_GET['app'] == 'Ghost' ) ) return $xpath;
            global $hcpp;

            // Check for bash shell user
            $user = $_SESSION['user'] ?? '';
            if ( ! empty( $_SESSION['look'] ) ) {
                $user = $_SESSION['look'];
            }
            $domain = preg_replace( '/[^a-zA-Z0-9\.\-]/', '', $_GET['domain'] ?? '' );
            $shell = $hcpp->run( "v-list-user $user json" )[ $user ]['SHELL'] ?? '';
            if ( $shell != 'bash' ) {
                $style = '<style>div.u-mb10{display:none;}</style>';
                $html = '<span class="u-mb10">Cannot continue. User "' . htmlspecialchars( $user ) . '" must have bash login ability.</span>';
                $hcpp->insert_html( $xpath, '//div[contains(@class, "form-container")]', $html, true );
                $hcpp->insert_html( $xpath, '/html/head', $style );
                return $xpath;
            }

            $style = '<style>#webapp_php_version, label[for="webapp_php_version"]{display:none;}</style>';
            $notice = '<div class="u-mb10">
                    The Ghost instance lives inside the "nodeapp" folder (next to "public_html"). It can be a
                    standalone instance in the domain root, or in a subfolder using the <b>Install Directory</b>
                    field above. Ghost requires MySQL 8, so the database is created on the MySQL 8 server
                    automatically.
                </div>';

            // Remove Hestia's public_html related data loss alert
            $alert_divs = $xpath->query( '//div[@role="alert"][.//p[contains(., "Data Loss Warning")]]' );
            foreach ( iterator_to_array( $alert_divs ) as $alert_div ) {
                $alert_div->parentNode->removeChild( $alert_div );
            }
            $hcpp->insert_html( $xpath, '/html/head', $style );

            // Insert our own alert about non-empty nodeapp folder
            $folder = "/home/$user/web/$domain/nodeapp";
            if ( is_dir( $folder ) && iterator_count( new \FilesystemIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) > 0 ) {
                $notice .= '<div class="alert alert-info u-mb10" role="alert">
                        <i class="fas fa-info"></i>
                        <div>
                            <p class="u-mb10">Data Loss Warning!</p>
                            <p class="u-mb10">Your nodeapp folder already has files uploaded to it. The installer will overwrite your files and/or the installation might fail.</p>
                            <p>Please make sure ~/web/' . htmlspecialchars( $domain ) . '/nodeapp is empty or an empty subdirectory is specified!</p>
                        </div>
                    </div>';
            } else {
                $notice .= '<div class="alert alert-info u-mb10" role="alert">
                            <i class="fas fa-info"></i>
                            <div>
                                <p class="u-mb10">Important</p>
                                <p class="u-mb10">Be sure to visit your website\'s /ghost/ subfolder to setup the administrator account.</p>
                            </div>
                          </div>';
            }
            $this->insert_after_heading( $xpath, $notice );

            // Ghost only works with MySQL 8: force the database host and create flag
            $mysql8 = self::mysql8_info();
            $script = '';
            foreach ( iterator_to_array( $xpath->query( '//select[@id="webapp_database_host"]' ) ) as $select ) {
                $found = false;
                foreach ( iterator_to_array( $xpath->query( './option', $select ) ) as $opt ) {
                    if ( $mysql8 !== null && $opt->getAttribute( 'value' ) === $mysql8['host'] ) {
                        $found = true;
                        $opt->setAttribute( 'selected', 'selected' );
                        $opt->nodeValue = 'MySQL 8 (' . $mysql8['host'] . ':' . $mysql8['port'] . ')';
                        continue;
                    }
                    $select->removeChild( $opt );
                }
                if ( ! $found && $mysql8 !== null ) {
                    $opt = $xpath->document->createElement( 'option' );
                    $opt->setAttribute( 'value', $mysql8['host'] );
                    $opt->setAttribute( 'selected', 'selected' );
                    $opt->appendChild( $xpath->document->createTextNode( 'MySQL 8 (' . $mysql8['host'] . ':' . $mysql8['port'] . ')' ) );
                    $select->appendChild( $opt );
                }
                // Hide the row, the database server is fixed
                $row = $select;
                while ( $row !== null && strpos( (string) $row->getAttribute( 'class' ), 'u-mb10' ) === false ) {
                    $row = $row->parentNode;
                }
                if ( $row !== null ) $row->setAttribute( 'style', 'display:none;' );
            }
            foreach ( iterator_to_array( $xpath->query( '//input[@id="webapp_database_create"]' ) ) as $checkbox ) {
                $checkbox->setAttribute( 'checked', 'checked' );
                $row = $checkbox;
                while ( $row !== null && strpos( (string) $row->getAttribute( 'class' ), 'form-check' ) === false ) {
                    $row = $row->parentNode;
                }
                if ( $row !== null ) $row->setAttribute( 'style', 'display:none;' );
            }
            if ( $mysql8 !== null ) {
                $script = '<script>(function(){'
                    . 'var h=document.getElementById("webapp_database_host");'
                    . 'if(h){h.value=' . json_encode( $mysql8['host'] ) . ';}'
                    . 'var c=document.getElementById("webapp_database_create");'
                    . 'if(c){c.checked=true;}'
                    . '})();</script>';
            } else {
                $hcpp->insert_html( $xpath, '//div[contains(@class, "form-container")]',
                    '<div class="alert alert-danger u-mb10" role="alert">MySQL 8 is not available. Install the hcpp-mysql8 plugin first.</div>', true );
            }
            if ( ! empty( $script ) ) {
                $hcpp->insert_html( $xpath, '/html/body', $script );
            }
            return $xpath;
        }

        /**
         * Install, uninstall, or setup Ghost with the given options
         * This can be invoked from the command line v-invoke-plugin and
         * is used by the webapp installer.
         */
        public function hcpp_invoke_plugin( $args ) {
            if ( ! is_array( $args ) || count( $args ) < 1 ) return $args;
            global $hcpp;

            if ( $args[0] == 'ghost_setup' ) {
                try {
                    $options = isset( $args[1] ) ? json_decode( $args[1], true ) : null;
                    if ( ! is_array( $options ) ) throw new \RuntimeException( 'Invalid Ghost options.' );
                    $hcpp->log( $options );
                    $this->ghost_setup( $options );
                    echo 'OK: Ghost installed at ' . $options['ghost_folder'] . ' using NodeJS ' . $options['node_version'] . "\n";
                } catch ( \Throwable $e ) {
                    echo 'ERROR: ' . $e->getMessage() . "\n";
                }
            }
            return $args;
        }

        /**
         * Set up a Ghost instance in the nodeapp folder of the given domain.
         */
        private function ghost_setup( $options ) {
            global $hcpp;
            foreach ( ['user','domain','ghost_email','ghost_folder','database_name','database_user','database_password','database_host','node_version'] as $key ) {
                if ( ! isset( $options[ $key ] ) || $options[ $key ] === '' ) {
                    throw new \RuntimeException( "Missing option: $key" );
                }
            }
            $user = $options['user'];
            $domain = $options['domain'];
            if ( ! preg_match( '/^[a-zA-Z0-9._-]+$/', $user ) || ! preg_match( '/^[a-zA-Z0-9._-]+$/', $domain ) ) {
                throw new \RuntimeException( 'Invalid user or domain.' );
            }
            $shell = $hcpp->run( "v-list-user $user json" )[ $user ]['SHELL'] ?? '';
            if ( $shell != 'bash' ) {
                throw new \RuntimeException( 'User "' . $user . '" must have bash login ability.' );
            }

            // Ghost only supports MySQL 8
            $mysql8 = self::mysql8_info();
            if ( $mysql8 === null ) throw new \RuntimeException( 'MySQL 8 is not configured on this server.' );
            if ( $options['database_host'] !== $mysql8['host'] ) {
                throw new \RuntimeException( 'Ghost requires MySQL 8; use the ' . $mysql8['host'] . ' database host.' );
            }

            // NodeJS version must be a Ghost-compatible version that is installed
            $node_version = (string) $options['node_version'];
            if ( ! preg_match( '/^v(\d+)\.(\d+)\.(\d+)$/', $node_version, $m ) ) {
                throw new \RuntimeException( 'Invalid NodeJS version: ' . $node_version );
            }
            $minimum = self::NODE_MINIMUMS[ $m[1] ] ?? '';
            if ( $minimum === '' || version_compare( $m[1] . '.' . $m[2] . '.' . $m[3], $minimum, '<' ) ) {
                throw new \RuntimeException( 'Ghost requires NodeJS 22.24.0+, 24.24.0+ or 26.15.1+.' );
            }
            if ( ! is_file( '/opt/nvm/versions/node/' . $node_version . '/bin/node' ) ) {
                throw new \RuntimeException( 'NodeJS ' . $node_version . ' is not installed.' );
            }

            // Normalize the install directory (always inside nodeapp)
            $folder = trim( (string) $options['ghost_folder'] );
            if ( $folder === '' ) $folder = '/';
            if ( $folder[0] !== '/' ) $folder = '/' . $folder;
            if ( strpos( $folder, '..' ) !== false ) {
                throw new \RuntimeException( 'Invalid install directory.' );
            }
            $folder = '/' . trim( (string) preg_replace( '#/+#', '/', $folder ), '/' );
            $nodeapp_folder = "/home/$user/web/$domain/nodeapp";
            if ( ! is_dir( "/home/$user/web/$domain" ) ) {
                throw new \RuntimeException( 'Web domain does not exist.' );
            }
            if ( ! is_dir( $nodeapp_folder ) ) {
                mkdir( $nodeapp_folder, 0755, true );
                chown( $nodeapp_folder, $user );
                chgrp( $nodeapp_folder, $user );
            }
            $ghost_folder = $nodeapp_folder . ( $folder === '/' ? '' : $folder );
            $hcpp->runuser( $user, 'mkdir -p ' . escapeshellarg( $ghost_folder ) );

            // Copy our nodeapp skeleton (config template, PM2 config, content settings)
            $hcpp->copy_folder( __DIR__ . '/nodeapp', $ghost_folder, $user );

            // Shared Ghost code and themes, per site content
            $hcpp->runuser( $user, 'ln -sfn /opt/ghost/current ' . escapeshellarg( $ghost_folder . '/current' ) );
            $hcpp->runuser( $user, 'mkdir -p ' . escapeshellarg( $ghost_folder . '/content' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/apps' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/data' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/files' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/images' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/logs' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/media' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/public' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/settings' )
                . ' ' . escapeshellarg( $ghost_folder . '/content/tmp' )
                . ' && ln -sfn /opt/ghost/content/themes ' . escapeshellarg( $ghost_folder . '/content/themes' ) );

            file_put_contents( $ghost_folder . '/.nvmrc', $node_version );
            chown( $ghost_folder . '/.nvmrc', $user );
            chgrp( $ghost_folder . '/.nvmrc', $user );

            // Allocate a port for the ghost app
            $hcpp->nodeapp->shutdown_apps( $nodeapp_folder );
            $hcpp->nodeapp->allocate_ports( $nodeapp_folder );
            $port = 0;
            $ports_file = "/usr/local/hestia/data/hcpp/ports/$user/$domain.ports";
            if ( is_file( $ports_file ) ) {
                foreach ( file( $ports_file ) as $line ) {
                    if ( preg_match( '/\$ghost_port\s+(\d+)\s*;/', $line, $match ) ) {
                        $port = (int) $match[1];
                        break;
                    }
                }
            }
            if ( $port === 0 ) throw new \RuntimeException( 'Unable to allocate a port for Ghost.' );

            // Build config.production.json from the template
            $config_file = $ghost_folder . '/config.production.json';
            $config = json_decode( (string) file_get_contents( $config_file ), true );
            if ( ! is_array( $config ) ) {
                throw new \RuntimeException( 'Unable to read the Ghost config template.' );
            }
            $ssl_dir = "/home/$user/conf/web/$domain/ssl";
            $ssl = is_dir( $ssl_dir ) && iterator_count( new \FilesystemIterator( $ssl_dir, \FilesystemIterator::SKIP_DOTS ) ) > 0;
            $subfolder = $folder === '/' ? '' : $folder;
            $config['url'] = ( $ssl ? 'https://' : 'http://' ) . $domain . $subfolder;
            $config['server']['port'] = $port;
            $config['server']['host'] = '127.0.0.1';
            $config['database']['client'] = 'mysql';
            $config['database']['connection'] = [
                'host' => $mysql8['host'],
                'port' => (int) $mysql8['port'],
                'user' => $options['database_user'],
                'password' => $options['database_password'],
                'database' => $options['database_name'],
                'charset' => 'utf8mb4',
            ];
            $config['mail']['from'] = $options['ghost_email'];
            $config['paths']['contentPath'] = $ghost_folder . '/content';
            $json = json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
            file_put_contents( $config_file, $json );
            file_put_contents( $ghost_folder . '/config.development.json', $json );
            chown( $config_file, $user );
            chgrp( $config_file, $user );
            chown( $ghost_folder . '/config.development.json', $user );
            chgrp( $ghost_folder . '/config.development.json', $user );

            // Nginx: use the NodeApp proxy template and (re)generate nodeapp locations
            $domain_info = $hcpp->run( 'v-list-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' json' );
            $ext = isset( $domain_info[ $domain ]['PROXY_EXT'] ) ? $domain_info[ $domain ]['PROXY_EXT'] : '';
            $ext = str_replace( ' ', ',', $ext );
            $hcpp->run( 'v-change-web-domain-proxy-tpl ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . " 'NodeApp' " . escapeshellarg( $ext ) . " 'no'" );
            $hcpp->nodeapp->generate_nginx_files( $nodeapp_folder );

            // The proxy template change may already have started the app; don't start it twice
            $online = false;
            $pm2 = $hcpp->nodeapp->get_pm2_list( $user );
            if ( is_array( $pm2 ) ) {
                foreach ( $pm2 as $p ) {
                    $cwd = $p['pm2_env']['pm_cwd'] ?? ( $p['pm2_env']['cwd'] ?? '' );
                    if ( ( $p['pm2_env']['status'] ?? '' ) === 'online'
                        && strpos( $p['name'] ?? '', 'ghost |' ) === 0
                        && rtrim( $cwd, '/' ) === $ghost_folder ) {
                        $online = true;
                        break;
                    }
                }
            }
            if ( ! $online ) {
                $hcpp->nodeapp->startup_apps( $nodeapp_folder );
            }
            $hcpp->run( 'v-restart-proxy' );

            // Wait for Ghost to answer on its port (first boot runs DB migrations)
            $started = false;
            $http_code = '';
            for ( $i = 0; $i < 60; $i++ ) {
                $probe = 'http://127.0.0.1:' . $port . ( $subfolder === '' ? '/' : $subfolder . '/' );
                $code = trim( (string) shell_exec( 'curl -s -o /dev/null -w "%{http_code}" --max-time 2 ' . escapeshellarg( $probe ) . ' 2>/dev/null' ) );
                if ( $code !== '' && $code !== '000' ) {
                    $http_code = $code;
                    if ( (int) $code >= 200 && (int) $code < 400 ) {
                        $started = true;
                        break;
                    }
                }
                sleep( 2 );
            }
            if ( ! $started ) {
                $log = '';
                $log_files = glob( "/home/$user/.pm2/logs/ghost-out*.log" );
                if ( ! empty( $log_files ) ) {
                    $log = trim( (string) shell_exec( 'tail -n 15 ' . escapeshellarg( end( $log_files ) ) . ' 2>/dev/null' ) );
                }
                if ( $log === '' ) {
                    $logs = glob( $ghost_folder . '/content/logs/*.log' );
                    if ( ! empty( $logs ) ) {
                        $log = trim( (string) shell_exec( 'tail -n 15 ' . escapeshellarg( end( $logs ) ) . ' 2>/dev/null' ) );
                    }
                }
                throw new \RuntimeException(
                    'Ghost did not start (HTTP ' . ( $http_code === '' ? '000' : $http_code ) . ').' . ( $log !== '' ? ' ' . $log : '' ),
                );
            }
        }

        /**
         * Check daily for Ghost updates and install them into the shared /opt/ghost.
         */
        public function nodeapp_autoupdate() {
            global $hcpp;

            $current = '';
            $pkg = '/opt/ghost/current/package.json';
            if ( is_file( $pkg ) ) {
                $json = json_decode( (string) file_get_contents( $pkg ), true );
                if ( is_array( $json ) && ! empty( $json['version'] ) ) $current = ltrim( (string) $json['version'], 'v' );
            }
            if ( $current === '' ) return;

            // Latest Ghost release tag, with git ls-remote fallback when the API is rate limited
            $latest = '';
            if ( method_exists( $hcpp, 'find_latest_repo_tag' ) ) {
                $tag = trim( (string) $hcpp->find_latest_repo_tag( 'https://github.com/TryGhost/Ghost' ) );
                if ( preg_match( '/^v?(\d+\.\d+\.\d+)$/', $tag, $match ) ) $latest = $match[1];
            }
            if ( $latest === '' ) {
                $out = [];
                exec( "git ls-remote --tags https://github.com/TryGhost/Ghost.git 'refs/tags/v*' 2>/dev/null", $out );
                foreach ( $out as $line ) {
                    if ( preg_match( '#refs/tags/v(\d+\.\d+\.\d+)$#', trim( $line ), $match ) ) {
                        if ( $latest === '' || version_compare( $match[1], $latest, '>' ) ) $latest = $match[1];
                    }
                }
            }
            $hcpp->log( "Ghost shared install: v$current vs latest v$latest" );
            if ( $latest === '' || ! version_compare( $latest, $current, '>' ) ) return;

            $major = $this->default_nodejs_major();
            $node_version = $major === '' ? '' : self::installed_node_version( $major );
            if ( $node_version === '' ) {
                $hcpp->log( 'Ghost autoupdate: no compatible NodeJS version installed' );
                return;
            }

            $hcpp->nodeapp->do_maintenance( function ( $pm2_list ) use ( $hcpp, $latest, $node_version ) {
                $cmd = 'su -s /bin/bash ghost -c "export NVM_DIR=/opt/nvm && source /opt/nvm/nvm.sh && nvm use '
                    . $node_version . ' >/dev/null && cd /opt/ghost && ghost install ' . $latest
                    . ' --dir /opt/ghost --no-prompt --no-setup --no-start --no-enable --no-checkmem"';
                $hcpp->log( $cmd );
                $hcpp->log( shell_exec( $cmd . ' 2>&1' ) );
            }, [ $major ], [ 'ghost' ] );
        }
    }
    global $hcpp;
    $hcpp->register_plugin( Ghost::class );
}
