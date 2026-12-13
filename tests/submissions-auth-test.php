<?php
/**
 * Lightweight checks for the HVAC submissions REST routes.
 *
 * Stubs the WordPress functions these handlers call so the suite runs under
 * `php tests/submissions-auth-test.php` without a WordPress install.
 */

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
    public $params;

    public function __construct(array $params = []) {
        $this->params = $params;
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
    public $show_errors = false;
    public $tables = [];
    public $columns = [];
    public $user_names = [];

    public function suppress_errors($suppress = true) {
        $previous = $this->show_errors;
        $this->show_errors = (bool) $suppress;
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
        if (stripos($query, 'SHOW TABLES') !== false) {
            if (stripos($plain, 'crm_clients') !== false && isset($this->tables['wp_crm_clients'])) {
                return 'wp_crm_clients';
            }
            if (stripos($plain, 'hvac_unit_items') !== false && isset($this->tables['wp_hvac_unit_items'])) {
                return 'wp_hvac_unit_items';
            }
            if (stripos($plain, 'hvac_signoffs') !== false && isset($this->tables['wp_hvac_signoffs'])) {
                return 'wp_hvac_signoffs';
            }
            if (stripos($plain, 'hvac_submissions') !== false && isset($this->tables['wp_hvac_submissions'])) {
                return 'wp_hvac_submissions';
            }
            return null;
        }
        if (stripos($query, 'COUNT(') !== false && stripos($query, 'hvac_submissions') !== false) {
            return (string) count($this->scoped_submissions($query, false));
        }
        return null;
    }

    public function get_col($query) {
        $this->queries[] = $query;
        $plain = str_replace('`', '', (string) $query);
        if (stripos($plain, 'SHOW COLUMNS FROM') === false) {
            return [];
        }
        foreach ($this->columns as $table => $cols) {
            if (strpos($plain, $table) !== false) {
                return $cols;
            }
        }
        return [];
    }

    public function get_results($query) {
        $this->queries[] = $query;
        $this->assert_explicit_columns($query);
        if (stripos($query, 'hvac_submissions') !== false && stripos($query, 'SELECT') !== false) {
            return $this->scoped_submissions($query, true);
        }
        if (stripos($query, 'hvac_unit_items') !== false) {
            return $this->rows_for_submission($query, 'wp_hvac_unit_items');
        }
        if (stripos($query, 'hvac_signoffs') !== false) {
            return $this->rows_for_submission($query, 'wp_hvac_signoffs');
        }
        return [];
    }

    public function get_row($query) {
        $rows = $this->get_results($query);
        return isset($rows[0]) ? $rows[0] : null;
    }

    private function assert_explicit_columns($query) {
        if (preg_match('/SELECT\s+(?!COUNT)(?:DISTINCT\s+)?(?:s\.)?\*/i', $query)) {
            throw new RuntimeException('Submission query must list columns explicitly: ' . $query);
        }
        if (stripos($query, 'raw_json') !== false) {
            throw new RuntimeException('raw_json must not appear in a read query: ' . $query);
        }
        if (stripos($query, 'hvac_submissions') !== false && !preg_match('/c\.business_id\s*=\s*\d+/', $query)) {
            throw new RuntimeException('Submission query is not business-scoped: ' . $query);
        }
    }

    private function scoped_submissions($query, $with_technician) {
        if (!preg_match('/c\.business_id\s*=\s*(\d+)/', $query, $biz)) {
            throw new RuntimeException('Missing business scope');
        }
        $business_id = (int) $biz[1];
        $guard = 0;
        if (preg_match('/AND\s+(\d+)\s*>\s*0/', $query, $guard_match)) {
            $guard = (int) $guard_match[1];
        }
        $include_orphans = $guard > 0 && preg_match('/client_id\s+IS\s+NULL/i', $query);
        $only_id = null;
        if (preg_match('/s\.id\s*=\s*(\d+)/', $query, $id_match)) {
            $only_id = (int) $id_match[1];
        }

        $rows = [];
        foreach ($this->tables['wp_hvac_submissions'] as $submission) {
            if ($only_id !== null && (int) $submission['id'] !== $only_id) {
                continue;
            }
            $client_id = $submission['client_id'];
            $client = null;
            if ($client_id !== null && $client_id !== '' && (int) $client_id !== 0) {
                foreach ($this->tables['wp_crm_clients'] as $candidate) {
                    if ((int) $candidate['id'] === (int) $client_id) {
                        $client = $candidate;
                        break;
                    }
                }
            }
            $in_scope = $client && (int) $client['business_id'] === $business_id;
            $orphan = $client_id === null || $client_id === '' || (int) $client_id === 0;
            if (!$in_scope && $include_orphans && $orphan) {
                $in_scope = true;
            }
            if (!$in_scope) {
                continue;
            }
            if ($with_technician && stripos($query, 'technician_name') !== false) {
                $tech_id = isset($submission['technician_id']) ? (int) $submission['technician_id'] : 0;
                $submission['technician_name'] = isset($this->user_names[$tech_id]) ? $this->user_names[$tech_id] : null;
            }
            $rows[] = $submission;
        }

        usort($rows, function ($a, $b) {
            return strcmp((string) $b['created_at'], (string) $a['created_at']);
        });

        if (preg_match('/LIMIT\s+(\d+)\s+OFFSET\s+(\d+)/i', $query, $limit)) {
            $rows = array_slice($rows, (int) $limit[2], (int) $limit[1]);
        }
        return $rows;
    }

    private function rows_for_submission($query, $table) {
        if (!preg_match('/submission_id\s*=\s*(\d+)/', $query, $match)) {
            return [];
        }
        $id = (int) $match[1];
        $rows = [];
        foreach ($this->tables[$table] as $row) {
            if ((int) $row['submission_id'] === $id) {
                $rows[] = $row;
            }
        }
        return $rows;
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

function is_user_logged_in() {
    return !empty($GLOBALS['hvac_test_user']['id']);
}

function current_user_can($cap) {
    return !empty($GLOBALS['hvac_test_user']['caps'][$cap]);
}

function get_option($key, $default = false) {
    if (array_key_exists($key, $GLOBALS['hvac_test_options'])) {
        return $GLOBALS['hvac_test_options'][$key];
    }
    return $default;
}

function register_rest_route($namespace, $route, $args) {
    $GLOBALS['hvac_routes'][] = [
        'namespace' => $namespace,
        'route' => $route,
        'args' => $args,
    ];
}

$GLOBALS['hvac_test_user'] = ['id' => 0, 'caps' => []];
$GLOBALS['hvac_test_options'] = ['service_os_crm_business_id' => 7];
$GLOBALS['hvac_routes'] = [];

$wpdb = new Fake_Wpdb();
$wpdb->columns = [
    'wp_hvac_submissions' => [
        'id', 'uuid', 'ji_contract', 'ji_wo', 'ji_property', 'ji_date', 'ji_tech', 'ji_visit',
        'property_address', 'technician_id', 'client_id', 'created_at', 'raw_json',
    ],
    'wp_hvac_unit_items' => [
        'id', 'submission_id', 'unit_number', 'checks_json', 'sup', 'ret', 'dt', 'fs',
        'notes', 'init', 'status', 'raw_json',
    ],
    'wp_hvac_signoffs' => [
        'id', 'submission_id', 'signoff_type', 'printed_name', 'signature_data', 'signed_at',
    ],
    'wp_crm_clients' => [
        'id', 'business_id', 'first_name', 'last_name', 'email', 'company_name', 'address',
    ],
];
$wpdb->user_names = [4 => 'Alex Rivera'];
$wpdb->tables = [
    'wp_crm_clients' => [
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
            'business_id' => 8,
            'first_name' => 'Casey',
            'last_name' => 'Quinn',
            'email' => 'casey.quinn@example.test',
            'company_name' => 'Pine Street Cooling',
            'address' => '200 Pine Street',
        ],
    ],
    'wp_hvac_submissions' => [
        submission_row(10, 1, '2026-03-03 09:00:00', '100 Oak Street'),
        submission_row(11, 2, '2026-03-01 09:00:00', '200 Pine Street'),
        submission_row(12, null, '2026-03-02 09:00:00', 'Walk-in visit'),
    ],
    'wp_hvac_unit_items' => [
        [
            'id' => 50,
            'submission_id' => 10,
            'unit_number' => 1,
            'checks_json' => '{"coil":true}',
            'sup' => '55',
            'ret' => '72',
            'dt' => '17',
            'fs' => '20x20x1',
            'notes' => 'Filter replaced',
            'init' => 'AR',
            'status' => 'ok',
            'raw_json' => 'RAWJSON-SENTINEL-DO-NOT-LEAK',
        ],
    ],
    'wp_hvac_signoffs' => [
        [
            'id' => 70,
            'submission_id' => 10,
            'signoff_type' => 'technician_signature',
            'printed_name' => 'Alex Rivera',
            'signature_data' => 'signed-by-alex',
            'signed_at' => '2026-03-03 10:00:00',
        ],
    ],
];

function submission_row($id, $client_id, $created_at, $property) {
    return [
        'id' => $id,
        'uuid' => '00000000-0000-4000-8000-' . str_pad((string) $id, 12, '0', STR_PAD_LEFT),
        'ji_contract' => 'C-' . $id,
        'ji_wo' => 'WO-' . $id,
        'ji_property' => $property,
        'ji_date' => '2026-03-03',
        'ji_tech' => 'Alex Rivera',
        'ji_visit' => 'Quarterly',
        'property_address' => $property,
        'technician_id' => 4,
        'client_id' => $client_id,
        'created_at' => $created_at,
        'raw_json' => 'RAWJSON-SENTINEL-DO-NOT-LEAK',
    ];
}

require dirname(__DIR__) . '/includes/class-public.php';

use ServiceOS_Industry_Plugin\Public_Checklist;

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

function as_admin() {
    $GLOBALS['hvac_test_user'] = ['id' => 2, 'caps' => ['manage_options' => true]];
}

function as_anonymous() {
    $GLOBALS['hvac_test_user'] = ['id' => 0, 'caps' => []];
}

function dispatch_list(array $params = []) {
    $request = new WP_REST_Request($params);
    $auth = Public_Checklist::can_read_submissions($request);
    if ($auth !== true) {
        return $auth;
    }
    return Public_Checklist::handle_get_submissions($request);
}

function dispatch_detail($id) {
    $request = new WP_REST_Request(['id' => $id]);
    $auth = Public_Checklist::can_read_submissions($request);
    if ($auth !== true) {
        return $auth;
    }
    return Public_Checklist::handle_get_submission_detail($request);
}

function contains_sentinel($value) {
    return strpos(json_encode($value), 'RAWJSON-SENTINEL-DO-NOT-LEAK') !== false;
}

require __DIR__ . '/stubs/enabled-module.php';
Public_Checklist::register_routes();

$list_route = null;
$detail_route = null;
foreach ($GLOBALS['hvac_routes'] as $route) {
    if ($route['route'] === '/hvac/submissions') {
        $list_route = $route;
    }
    if ($route['route'] === '/hvac/submissions/(?P<id>\d+)') {
        $detail_route = $route;
    }
}

check(
    is_array($list_route)
        && $list_route['args']['permission_callback'] === [Public_Checklist::class, 'can_read_submissions'],
    'list route permission callback is can_read_submissions'
);
check(
    is_array($detail_route)
        && $detail_route['args']['permission_callback'] === [Public_Checklist::class, 'can_read_submissions'],
    'detail route permission callback is can_read_submissions'
);
check(
    Public_Checklist::SUBMISSIONS_CAPABILITY === 'manage_options',
    'submissions capability is manage_options'
);

as_anonymous();
$anon_list = dispatch_list();
$anon_detail = dispatch_detail(10);
check(status_of($anon_list) === 401, 'anonymous list returns 401');
check(status_of($anon_detail) === 401, 'anonymous detail returns 401');

$GLOBALS['hvac_test_user'] = ['id' => 9, 'caps' => ['read' => true]];
check(status_of(dispatch_list()) === 403, 'logged-in user without manage_options gets 403 on list');
check(status_of(dispatch_detail(10)) === 403, 'logged-in user without manage_options gets 403 on detail');

as_admin();
$list = dispatch_list();
$body = payload_of($list);
$ids = array_map(function ($row) {
    return (int) $row['id'];
}, $body['data']);
sort($ids);
check(status_of($list) === 200, 'authorized list returns 200');
check($ids === [10, 12], 'authorized list returns only the site business and unassigned rows');
check((int) $body['total'] === 2, 'authorized list total counts only scoped rows');
check($body['data'][0]['technician_name'] === 'Alex Rivera', 'list includes the technician display name');
check(!contains_sentinel($body), 'list payload does not include raw_json');
foreach ($body['data'] as $row) {
    check(!array_key_exists('raw_json', $row), 'list row ' . $row['id'] . ' has no raw_json key');
}

$in_scope = dispatch_detail(10);
$detail = payload_of($in_scope);
check(status_of($in_scope) === 200, 'in-scope detail returns 200');
check((int) $detail['id'] === 10, 'in-scope detail returns the requested id');
check(isset($detail['units'][0]['checks_json']), 'detail includes unit items');
check($detail['signoffs'][0]['printed_name'] === 'Alex Rivera', 'detail includes signoffs for an authorized reader');
check(!array_key_exists('raw_json', $detail), 'detail submission has no raw_json key');
check(!array_key_exists('raw_json', $detail['units'][0]), 'detail unit item has no raw_json key');
check(!contains_sentinel($detail), 'detail payload does not include raw_json contents');

$out_of_scope = dispatch_detail(11);
check(status_of($out_of_scope) === 404, 'detail outside the site business returns 404');
check(status_of(dispatch_detail(999)) === 404, 'missing detail returns 404');

$capped = payload_of(dispatch_list(['per_page' => '1000', 'page' => '1']));
check((int) $capped['per_page'] === 100, 'per_page above 100 is capped at 100');
$saw_limit = false;
foreach ($wpdb->queries as $query) {
    if (strpos($query, 'LIMIT 100') !== false) {
        $saw_limit = true;
    }
}
check($saw_limit, 'capped list query uses LIMIT 100');

$page_two = payload_of(dispatch_list(['page' => 2, 'per_page' => 1]));
check(count($page_two['data']) === 1 && (int) $page_two['data'][0]['id'] === 12, 'page and per_page select the requested slice');

check(status_of(dispatch_list(['page' => '0'])) === 400, 'page of 0 is rejected');
check(status_of(dispatch_list(['per_page' => '0'])) === 400, 'per_page of 0 is rejected');
check(status_of(dispatch_list(['page' => 'abc'])) === 400, 'non-numeric page is rejected');
check(status_of(dispatch_list(['per_page' => '-5'])) === 400, 'negative per_page is rejected');

$GLOBALS['hvac_test_options']['service_os_crm_business_id'] = 0;
$unscoped = payload_of(dispatch_list());
check($unscoped['data'] === [] && (int) $unscoped['total'] === 0, 'unset business id returns no submissions');
check(status_of(dispatch_detail(12)) === 404, 'unset business id does not reveal an unassigned submission');
$GLOBALS['hvac_test_options']['service_os_crm_business_id'] = 7;

unset($wpdb->tables['wp_crm_clients']);
$no_clients = payload_of(dispatch_list());
check($no_clients['data'] === [], 'missing crm_clients table returns an empty list instead of every row');
check(status_of(dispatch_detail(10)) === 404, 'missing crm_clients table hides submission detail');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
