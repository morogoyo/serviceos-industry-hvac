<?php
/**
 * Checks for the public HVAC checklist submit and client-search routes.
 * Run with: php tests/public-endpoints-test.php
 */

namespace ServiceOS_Industry_Plugin {
    class Email {
        public static $sent = 0;

        public static function send($payload) {
            self::$sent++;
            return true;
        }
    }

    class Seeder {
        const SERVICE_PIPELINE_NAME = 'Service & Repair Pipeline';
    }
}

namespace {
    error_reporting(E_ALL);
    set_error_handler(function ($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    define('ABSPATH', __DIR__ . '/');
    class WP_Error {
        public $code;
        public $message;
        public $data;

        public function __construct($code, $message, $data = []) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_message() {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }

    class WP_REST_Response {
        public $data;
        public $status;
        public $headers = [];

        public function __construct($data, $status = 200) {
            $this->data = $data;
            $this->status = $status;
        }

        public function get_data() {
            return $this->data;
        }

        public function get_status() {
            return $this->status;
        }

        public function header($name, $value) {
            $this->headers[$name] = $value;
        }
    }

    class WP_REST_Request {
        public $json;
        public $headers;
        public $params;

        public function __construct($json = null, array $headers = [], array $params = []) {
            $this->json = $json;
            $this->headers = $headers;
            $this->params = $params;
        }

        public function get_json_params() {
            return $this->json;
        }

        public function get_body() {
            return $this->json === null ? '' : json_encode($this->json);
        }

        public function get_header($name) {
            foreach ($this->headers as $key => $value) {
                if (strcasecmp((string) $key, (string) $name) === 0) {
                    return $value;
                }
            }
            return null;
        }

        public function get_param($key) {
            return array_key_exists($key, $this->params) ? $this->params[$key] : null;
        }
    }

    class Fake_Wpdb {
        public $prefix = 'wp_';
        public $users = 'wp_users';
        public $last_error = '';
        public $insert_id = 0;
        public $queries = [];
        public $inserts = [];
        public $suppressed = false;
        public $columns = [];
        public $clients = [];

        public function suppress_errors($suppress = true) {
            $previous = $this->suppressed;
            $this->suppressed = (bool) $suppress;
            return $previous;
        }

        public function esc_like($text) {
            return addcslashes((string) $text, '_%\\');
        }

        public function prepare($sql, ...$args) {
            $index = 0;
            return preg_replace_callback('/%[dfs]/', function ($match) use (&$args, &$index) {
                if (!array_key_exists($index, $args)) {
                    throw new RuntimeException('prepare placeholder without a value');
                }
                $value = $args[$index];
                $index++;
                if ($match[0] === '%d') {
                    return (string) (int) $value;
                }
                if ($match[0] === '%f') {
                    return (string) (float) $value;
                }
                return "'" . str_replace("'", "\\'", (string) $value) . "'";
            }, $sql);
        }

        public function get_var($query) {
            $this->queries[] = $query;
            $plain = str_replace('\\', '', (string) $query);
            if (stripos($query, 'SHOW TABLES') !== false && stripos($plain, 'wp_crm_clients') !== false) {
                return 'wp_crm_clients';
            }
            return null;
        }

        public function get_col($query) {
            $this->queries[] = $query;
            $plain = str_replace('`', '', (string) $query);
            foreach ($this->columns as $table => $cols) {
                if (strpos($plain, $table) !== false) {
                    return $cols;
                }
            }
            return [];
        }

        public function get_results($query) {
            $this->queries[] = $query;
            if (stripos($query, 'crm_clients') === false || stripos($query, 'SELECT') === false) {
                return [];
            }
            if (preg_match('/\bemail\b|\baddress\b|\bphone\b|\bnotes\b/i', $query)) {
                throw new RuntimeException('client search query uses a private column: ' . $query);
            }
            if (!preg_match('/business_id`?\s*=\s*(\d+)/', $query, $biz)) {
                throw new RuntimeException('client search is not business-scoped: ' . $query);
            }
            $business_id = (int) $biz[1];
            preg_match_all('/`([A-Za-z0-9_]+)` LIKE \'([^\']*)\'/', $query, $likes, PREG_SET_ORDER);
            $rows = [];
            foreach ($this->clients as $client) {
                if ((int) $client['business_id'] !== $business_id) {
                    continue;
                }
                foreach ($likes as $like) {
                    $column = $like[1];
                    $needle = trim($like[2], '%');
                    $haystack = isset($client[$column]) ? (string) $client[$column] : '';
                    if ($needle !== '' && stripos($haystack, $needle) !== false) {
                        $rows[] = $client;
                        break;
                    }
                }
            }
            return $rows;
        }

        public function get_row($query) {
            $rows = $this->get_results($query);
            return isset($rows[0]) ? $rows[0] : null;
        }

        public function insert($table, $data, $formats = null) {
            $this->insert_id++;
            $data['id'] = $this->insert_id;
            $this->inserts[] = ['table' => $table, 'data' => $data];
            return 1;
        }
    }

    function is_wp_error($thing) {
        return $thing instanceof WP_Error;
    }

    function rest_ensure_response($data) {
        if ($data instanceof WP_REST_Response || $data instanceof WP_Error) {
            return $data;
        }
        return new WP_REST_Response($data, 200);
    }

    function absint($value) {
        return abs((int) $value);
    }

    function sanitize_text_field($value) {
        $value = is_scalar($value) ? (string) $value : '';
        $value = strip_tags($value);
        $value = preg_replace('/[\r\n\t ]+/', ' ', $value);
        return trim($value);
    }

    function sanitize_textarea_field($value) {
        return sanitize_text_field($value);
    }

    function wp_unslash($value) {
        return is_string($value) ? stripslashes($value) : $value;
    }

    function get_current_user_id() {
        return (int) $GLOBALS['hvac_test_user']['id'];
    }

    function current_time($type) {
        return '2026-03-03 12:00:00';
    }

    function wp_generate_uuid4() {
        return '00000000-0000-4000-8000-000000000099';
    }

    function wp_create_nonce($action) {
        return 'nonce-' . $action . '-' . get_current_user_id();
    }

    function wp_verify_nonce($nonce, $action) {
        $expected = wp_create_nonce($action);
        if (!is_string($nonce) || !hash_equals($expected, $nonce)) {
            return false;
        }
        return 1;
    }

    function get_option($key, $default = false) {
        if (array_key_exists($key, $GLOBALS['hvac_test_options'])) {
            return $GLOBALS['hvac_test_options'][$key];
        }
        return $default;
    }

    function get_transient($key) {
        if (!isset($GLOBALS['hvac_transients'][$key])) {
            return false;
        }
        $item = $GLOBALS['hvac_transients'][$key];
        if ($item['exp'] < time()) {
            unset($GLOBALS['hvac_transients'][$key]);
            return false;
        }
        return $item['value'];
    }

    function set_transient($key, $value, $ttl) {
        $GLOBALS['hvac_transients'][$key] = [
            'value' => $value,
            'exp' => time() + (int) $ttl,
        ];
        return true;
    }

    function register_rest_route($namespace, $route, $args) {
        $GLOBALS['hvac_routes'][] = [
            'namespace' => $namespace,
            'route' => $route,
            'args' => $args,
        ];
    }

    $GLOBALS['hvac_test_user'] = ['id' => 0];
    $GLOBALS['hvac_test_options'] = ['service_os_crm_business_id' => 7];
    $GLOBALS['hvac_transients'] = [];
    $GLOBALS['hvac_routes'] = [];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

    $wpdb = new Fake_Wpdb();
    $wpdb->columns = [
        'wp_crm_clients' => ['id', 'business_id', 'first_name', 'last_name', 'email', 'company_name', 'address'],
        'wp_hvac_submissions' => [
            'id', 'ji_contract', 'ji_wo', 'ji_property', 'ji_date', 'ji_tech', 'ji_visit',
            'technician_id', 'client_id', 'created_at', 'raw_json',
        ],
        'wp_hvac_unit_items' => [
            'id', 'submission_id', 'unit_number', 'equipment_type', 'serial_number', 'model_number',
            'checks_json', 'sup', 'ret', 'dt', 'fs', 'notes', 'init', 'status',
        ],
        'wp_hvac_signoffs' => [
            'id', 'submission_id', 'signoff_type', 'printed_name', 'signature_data', 'signed_at',
        ],
    ];
    $wpdb->clients = [
        [
            'id' => 1,
            'business_id' => 7,
            'first_name' => 'Jordan',
            'last_name' => 'Hale',
            'email' => 'jordan.hale@example.test',
            'company_name' => 'Riverside Mechanical',
            'address' => '100 Oak Street',
        ],
        [
            'id' => 2,
            'business_id' => 7,
            'first_name' => '',
            'last_name' => '',
            'email' => 'office@example.test',
            'company_name' => 'Harbor Air',
            'address' => '9 Dock Lane',
        ],
        [
            'id' => 3,
            'business_id' => 8,
            'first_name' => 'Jordan',
            'last_name' => 'Other',
            'email' => 'other.jordan@example.test',
            'company_name' => 'Elsewhere Cooling',
            'address' => '1 Elsewhere Road',
        ],
    ];

    require dirname(__DIR__) . '/includes/class-public.php';

    $passed = 0;
    $failed = 0;

    function check($condition, $message) {
        global $passed, $failed;
        if ($condition) {
            $passed++;
            echo "PASS {$message}\n";
            return;
        }
        $failed++;
        echo "FAIL {$message}\n";
    }

    function status_of($result) {
        if ($result instanceof WP_REST_Response) {
            return (int) $result->get_status();
        }
        if ($result instanceof WP_Error) {
            $data = $result->get_error_data();
            return (int) (is_array($data) && isset($data['status']) ? $data['status'] : 0);
        }
        return 0;
    }

    function payload_of($result) {
        if ($result instanceof WP_REST_Response) {
            return $result->get_data();
        }
        return null;
    }

    function at_ip($ip) {
        $_SERVER['REMOTE_ADDR'] = $ip;
    }

    function search($q) {
        return \ServiceOS_Industry_Plugin\Public_Checklist::handle_client_search(new WP_REST_Request(null, [], ['q' => $q]));
    }

    function report_payload() {
        return [
            'ji_property' => '100 Oak Street',
            'ji_date' => '2026-03-03',
            'ji_tech' => 'Alex Rivera',
            'ji_wo' => 'WO-100',
            'ji_contract' => 'C-100',
            'ji_visit' => 'Quarterly',
            'technician_id' => 0,
            'client_id' => 1,
            'units' => [[
                'unit_number' => 1,
                'serial_number' => '',
                'equipment_type' => 'Split System',
                'checks_json' => ['Coil' => true],
                'sup' => '55',
                'ret' => '72',
                'dt' => '17',
                'fs' => '20x20x1',
                'notes' => 'Filter replaced',
                'init' => 'AR',
                'status' => 'ok',
            ]],
            'signoffs' => [[
                'signoff_type' => 'technician_signature',
                'printed_name' => 'Alex Rivera',
                'signature_data' => 'signed-by-alex',
                'signed_at' => '2026-03-03',
            ]],
        ];
    }

    function submit($nonce) {
        $headers = [];
        if ($nonce !== null) {
            $headers['X-WP-Nonce'] = $nonce;
        }
        return \ServiceOS_Industry_Plugin\Public_Checklist::handle_submission(new WP_REST_Request(report_payload(), $headers));
    }

    require __DIR__ . '/stubs/enabled-module.php';
    \ServiceOS_Industry_Plugin\Public_Checklist::register_routes();
    $by_route = [];
    foreach ($GLOBALS['hvac_routes'] as $route) {
        $by_route[$route['route']] = $route['args']['permission_callback'];
    }
    check($by_route['/hvac/checklist-submit'] === '__return_true', 'checklist submit stays public');
    check($by_route['/hvac/client-search'] === '__return_true', 'client search stays public');

    at_ip('203.0.113.10');
    $short = search('Jo');
    check(status_of($short) === 400, 'two-character client search returns 400');
    check(status_of(search('')) === 400, 'empty client search returns 400');
    check(status_of(search('a')) === 400, 'one-character client search returns 400');

    $found = search('Jor');
    $rows = payload_of($found);
    check(status_of($found) === 200, 'three-character client search returns 200');
    check(is_array($rows) && count($rows) === 1, 'client search returns only the matching site-business client');
    check($rows[0] === ['id' => 1, 'name' => 'Jordan Hale'], 'client search returns id and display name');
    $encoded = json_encode($rows);
    check(strpos($encoded, 'example.test') === false, 'client search does not return an email');
    check(strpos($encoded, 'Oak Street') === false, 'client search does not return an address');
    check(strpos($encoded, 'Riverside') === false, 'client search does not return company as its own field');
    check(!array_key_exists('email', $rows[0]) && !array_key_exists('address', $rows[0]), 'client search row has no email or address keys');

    $company = payload_of(search('Har'));
    check($company === [['id' => 2, 'name' => 'Harbor Air']], 'a company-only client is returned as the display name');
    check(strpos(json_encode($company), 'Dock Lane') === false, 'company result does not include the address');
    check(strpos(json_encode($company), 'office@') === false, 'company result does not include the email');

    at_ip('203.0.113.11');
    $last = null;
    for ($i = 0; $i < 30; $i++) {
        $last = search('Jor');
    }
    check(status_of($last) === 200, 'the 30th client search in the window is allowed');
    $limited = search('Jor');
    check(status_of($limited) === 429, 'the 31st client search returns 429');
    check(
        $limited instanceof WP_REST_Response
            && isset($limited->headers['Retry-After'])
            && (int) $limited->headers['Retry-After'] >= 1,
        'client search 429 includes Retry-After'
    );

    at_ip('203.0.113.20');
    $before = count($wpdb->inserts);
    $missing = submit(null);
    check(status_of($missing) === 403, 'checklist submit without a nonce returns 403');
    $bad = submit('not-a-nonce');
    check(status_of($bad) === 403, 'checklist submit with a bad nonce returns 403');
    check(count($wpdb->inserts) === $before, 'a rejected nonce does not save a submission');
    check(\ServiceOS_Industry_Plugin\Email::$sent === 0, 'a rejected nonce does not send mail');

    $ok = submit(wp_create_nonce('wp_rest'));
    $saved = payload_of($ok);
    check(status_of($ok) === 200 && !empty($saved['success']), 'checklist submit with a valid nonce succeeds');
    check(isset($saved['submission_id']) && (int) $saved['submission_id'] > 0, 'a valid submit returns a submission id');
    check(\ServiceOS_Industry_Plugin\Email::$sent === 1, 'a valid submit sends the report email');

    at_ip('203.0.113.21');
    \ServiceOS_Industry_Plugin\Email::$sent = 0;
    $fifth = null;
    for ($i = 0; $i < 5; $i++) {
        $fifth = submit(wp_create_nonce('wp_rest'));
    }
    check(status_of($fifth) === 200, 'the 5th checklist submit in the window succeeds');
    $blocked = submit(wp_create_nonce('wp_rest'));
    check(status_of($blocked) === 429, 'the 6th checklist submit returns 429');
    check(
        $blocked instanceof WP_REST_Response
            && isset($blocked->headers['Retry-After'])
            && (int) $blocked->headers['Retry-After'] >= 1,
        'checklist submit 429 includes Retry-After'
    );
    check(\ServiceOS_Industry_Plugin\Email::$sent === 5, 'rate-limited submit does not send another email');

    $js = file_get_contents(dirname(__DIR__) . '/assets/js/checklist-core.js');
    check(strpos($js, 'client-search?q=') === false, 'checklist script does not request client search with an empty q');
    check(strpos($js, 'encodeURIComponent(q)') !== false, 'checklist script sends the typed search query');
    check(strpos($js, '250') !== false, 'checklist script debounces client search');

    $php = file_get_contents(dirname(__DIR__) . '/includes/class-public.php');
    check(strpos($php, 'data-nonce') !== false, 'the shortcode still outputs the wp_rest nonce');
    check(strpos($php, 'data-client-search-url') !== false, 'the shortcode outputs the client search URL');

    echo "\n{$passed} passed, {$failed} failed\n";
    exit($failed === 0 ? 0 : 1);
}
