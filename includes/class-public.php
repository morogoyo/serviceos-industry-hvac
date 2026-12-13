<?php
namespace ServiceOS_Industry_Plugin;

if (!defined('ABSPATH')) {
    exit;
}

class Public_Checklist {

    const MODULE_SLUG = 'hvac';

    /**
     * Capability required to read checklist submissions.
     *
     * ServiceOS CRM does not register a custom capability. Every CRM admin
     * menu, including industry module pages, is registered with manage_options
     * (service-os-crm/src/Admin/class-menu.php). CRM REST controllers only
     * check is_user_logged_in(), which would expose technician names and
     * signatures to any authenticated account. manage_options is the capability
     * that already gates the Field Checklists screen. The harness reads these
     * routes with rest_do_request() during that screen's render, so the
     * logged-in administrator still passes.
     */
    const SUBMISSIONS_CAPABILITY = 'manage_options';

    const SUBMISSIONS_PER_PAGE_DEFAULT = 20;
    const SUBMISSIONS_PER_PAGE_MAX = 100;

    /**
     * Columns safe to return for a submission. raw_json is intentionally absent.
     * technician_name is not stored here; it is the users.display_name alias.
     */
    const SUBMISSION_COLUMNS = [
        'id',
        'uuid',
        'ji_contract',
        'ji_wo',
        'ji_property',
        'ji_date',
        'ji_tech',
        'ji_visit',
        'property_address',
        'date_of_service',
        'work_order',
        'contract_number',
        'visit_type',
        'technician_id',
        'client_id',
        'created_at',
    ];

    const UNIT_COLUMNS = [
        'id',
        'submission_id',
        'unit_number',
        'item_index',
        'checked',
        'equipment_type',
        'serial_number',
        'model_number',
        'checks_json',
        'sup',
        'ret',
        'dt',
        'fs',
        'supply_temp',
        'return_temp',
        'delta_t',
        'filter_size',
        'notes',
        'init',
        'status',
    ];

    const SIGNOFF_COLUMNS = [
        'id',
        'submission_id',
        'item_label',
        'checked',
        'signoff_type',
        'printed_name',
        'signature_data',
        'signed_at',
    ];

    public static function register() {
        // Shortcodes wait until init 100 so the harness (init 99) has registered the module row.
        add_action('init', [__CLASS__, 'register_shortcodes'], 100);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
        add_action('plugins_loaded', [__CLASS__, 'maybe_migrate_tables']);
    }

    /**
     * True only when core is loaded and the hvac module row exists with is_enabled = 1.
     * Read-only: never writes is_enabled.
     */
    public static function is_module_enabled() {
        if (!class_exists('Service_OS_CRM\\Services\\Module_Service')) {
            return false;
        }

        try {
            $service = new \Service_OS_CRM\Services\Module_Service();
            $module  = $service->get_by_slug(self::MODULE_SLUG);
        } catch (\Throwable $e) {
            return false;
        }

        return !empty($module) && (int) $module->is_enabled === 1;
    }

    public static function register_shortcodes() {
        if (!self::is_module_enabled()) {
            return;
        }

        add_shortcode('hvac_checklist', [__CLASS__, 'render_checklist']);
        add_shortcode('hvac_field_checklist_10', [__CLASS__, 'render_field_checklist_10']);
        add_shortcode('hvac_field_checklist_52', [__CLASS__, 'render_field_checklist_52']);
    }

    public static function register_routes() {
        if (!self::is_module_enabled()) {
            return;
        }

        register_rest_route('crm/v1', '/hvac/checklist-submit', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'handle_submission'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('crm/v1', '/hvac/submissions', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'handle_get_submissions'],
            'permission_callback' => [__CLASS__, 'can_read_submissions'],
        ]);

        register_rest_route('crm/v1', '/hvac/submissions/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'handle_get_submission_detail'],
            'permission_callback' => [__CLASS__, 'can_read_submissions'],
        ]);

        register_rest_route('crm/v1', '/hvac/client-search', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'handle_client_search'],
            'permission_callback' => '__return_true',
        ]);
    }

    /**
     * Default per-unit checklist items shared by [hvac_checklist] and the fixed field forms.
     */
    private static function default_items() {
        return [
            ['item_label' => __('Evaporator coil — light inspect & surface clean', 'serviceos-industry-hvac')],
            ['item_label' => __('Flush and treat condensate drain lines', 'serviceos-industry-hvac')],
            ['item_label' => __('Inspect control systems and safety devices', 'serviceos-industry-hvac')],
            ['item_label' => __('Check contactors and electrical components', 'serviceos-industry-hvac')],
            ['item_label' => __('Replace all air filters (included)', 'serviceos-industry-hvac')],
            ['item_label' => __('Inspect condenser fan blades and motors', 'serviceos-industry-hvac')],
            ['item_label' => __('Check refrigerant levels and system condition', 'serviceos-industry-hvac')],
            ['item_label' => __('Inspect for visible leaks / abnormal condensation', 'serviceos-industry-hvac')],
            ['item_label' => __('Evaluate overall system performance', 'serviceos-industry-hvac')],
            ['item_label' => __('Service report provided after visit', 'serviceos-industry-hvac')],
        ];
    }

    public static function render_field_checklist_10($atts = []) {
        return self::render_field_template('checklist-10.php', 10, 'hvac10_', 'hvac_10unit_v1');
    }

    public static function render_field_checklist_52($atts = []) {
        return self::render_field_template('checklist-52.php', 52, 'hvac52_', 'hvac_52unit_v1');
    }

    /**
     * Render a fixed-size field form. Submit goes through checklist-core.js to
     * POST /crm/v1/hvac/checklist-submit, the same save path as [hvac_checklist].
     */
    private static function render_field_template($file, $unit_count, $wid_prefix, $storage_key) {
        $wid        = $wid_prefix . uniqid();
        $items      = array_map(function ($it) {
            return $it['item_label'];
        }, self::default_items());
        $item_count = count($items);
        $total_items = $unit_count * $item_count;

        $settings       = get_option('hvac_settings', []);
        $company        = $settings['company'] ?? 'ServicePro Field';
        $recipient_name = $settings['recipient_name'] ?? 'the administrator';
        $phone          = $settings['phone'] ?? '';
        $website        = $settings['website'] ?? '';
        $rest_url       = rest_url('crm/v1/hvac/checklist-submit');
        $nonce          = wp_create_nonce('wp_rest');

        ob_start();
        include SERVICEOS_IP_PATH . 'templates/' . $file;
        return ob_get_clean();
    }

    public static function render_checklist($atts) {
        $atts = shortcode_atts([
            'units'                   => '10',
            'max_units'               => '10',
            'allow_unit_add_remove'   => '0',
            'items'                   => '[]',
            'client_source'           => 'search_dropdown',
            'ji_wo'                   => '',
            'ji_contract'             => '',
            'allow_wo_override'       => '1',
            'enforce_assignment_lock' => '0',
            'auto_track'              => '1',
            'technician_lock'         => '0',
            'navy_color'              => '#001C32',
            'orange_color'            => '#E07820',
        ], $atts);

        if ('1' === $atts['technician_lock'] && !current_user_can('edit_posts')) {
            return '<div class="hvac-error" style="padding:20px;background:var(--card-bg,#fff);border:1px solid var(--error,#ba1a1a);border-radius:8px;color:var(--error,#ba1a1a);font-family:Arial,sans-serif;">'
                . __('Access Restricted: You are not assigned to this operational ticket.', 'serviceos-industry-hvac')
                . '</div>';
        }

        $unit_count = absint($atts['units']);
        $unit_count = max(1, min(99, $unit_count));

        $max_units = absint($atts['max_units']);
        $max_units = max($unit_count, min(99, $max_units));

        $allow_add_remove = $atts['allow_unit_add_remove'] === '1';
        $client_source = sanitize_text_field($atts['client_source']);

        $items_raw = json_decode($atts['items'], true);
        if (!is_array($items_raw) || empty($items_raw)) {
            $items_raw = self::default_items();
        }
        $item_labels = array_map(function($it) {
            return $it['item_label'] ?? '';
        }, $items_raw);
        $item_count = count($item_labels);

        $wo_value = sanitize_text_field($atts['ji_wo']);
        if (empty($wo_value) && !empty($_GET['wo_id'])) {
            $wo_value = sanitize_text_field(wp_unslash($_GET['wo_id']));
        }
        $contract_value = sanitize_text_field($atts['ji_contract']);
        if (empty($contract_value) && !empty($_GET['contract_id'])) {
            $contract_value = sanitize_text_field(wp_unslash($_GET['contract_id']));
        }
        $wo_readonly = $wo_value && !$atts['allow_wo_override'] ? ' readonly' : '';
        $assignment_lock = (bool) $atts['enforce_assignment_lock'];
        $tech_readonly = $assignment_lock ? ' readonly' : '';

        $current_user = wp_get_current_user();
        $tech_name = '';
        if ($current_user && $current_user->exists()) {
            $tech_name = $current_user->display_name;
            $tech_readonly = ' readonly';
        }

        $prefill_client_name = '';
        $prefill_property = '';
        $prefill_contract = '';
        if ($client_source === 'url_param' && !empty($_GET['client_id'])) {
            global $wpdb;
            $cid = absint($_GET['client_id']);
            $clients_table = $wpdb->prefix . 'crm_clients';
            if ($wpdb->get_var("SHOW TABLES LIKE '{$clients_table}'") === $clients_table) {
                $client = $wpdb->get_row($wpdb->prepare(
                    "SELECT first_name, last_name, address, company FROM {$clients_table} WHERE id = %d", $cid
                ));
                if ($client) {
                    $prefill_client_name = trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? ''));
                    $prefill_property = $client->address ?? '';
                }
            }
        }

        $wid = 'hvac_' . uniqid();
        $storage_key = 'hvac_checklist_v2';

        $settings = get_option('hvac_settings', []);
        $company = $settings['company'] ?? 'ServicePro Field';
        $recipient_name = $settings['recipient_name'] ?? 'the administrator';
        $rest_url = rest_url('crm/v1/hvac/checklist-submit');
        $nonce = wp_create_nonce('wp_rest');

        $navy = esc_attr($atts['navy_color']);
        $orange = esc_attr($atts['orange_color']);
        $total_items = $unit_count * $item_count;
        $items_json_esc = esc_attr(json_encode($item_labels));

        ob_start();
        ?>
<style id="hvac-elementor-style-<?php echo esc_attr($wid); ?>">
#<?php echo esc_attr($wid); ?> { --navy: <?php echo $navy; ?>; --orange: <?php echo $orange; ?>; }
</style>
<div class="hvac-wrap" id="<?php echo esc_attr($wid); ?>"
     data-recipient="<?php echo esc_attr($recipient_name); ?>"
     data-wo-override="<?php echo esc_attr($atts['allow_wo_override']); ?>"
     data-assignment-lock="<?php echo $assignment_lock ? '1' : '0'; ?>"
     data-auto-track="<?php echo esc_attr($atts['auto_track']); ?>"
     data-technician-lock="<?php echo esc_attr($atts['technician_lock']); ?>"
     data-default-units="<?php echo $unit_count; ?>"
     data-max-units="<?php echo $max_units; ?>"
     data-allow-add-remove="<?php echo $allow_add_remove ? '1' : '0'; ?>"
     data-items="<?php echo $items_json_esc; ?>"
     data-client-source="<?php echo esc_attr($client_source); ?>"
     data-storage-key="<?php echo esc_attr($storage_key); ?>"
     data-rest-url="<?php echo esc_url($rest_url); ?>"
     data-client-search-url="<?php echo esc_url(rest_url('crm/v1/hvac/client-search')); ?>"
     data-nonce="<?php echo esc_attr($nonce); ?>">

  <div class="hvac-header">
    <div class="hvac-header-main">
      <div class="hvac-brand">
        <h2><?php echo esc_html($company); ?></h2>
        <p>Technician Service Checklist — <?php echo $unit_count; ?> Unit Split System</p>
      </div>
      <div class="hvac-contact">
        <span class="hvac-phone"><?php echo esc_html($settings['phone'] ?? '(786) 322-0638'); ?></span>
        <span class="hvac-site"><?php echo esc_html($settings['website'] ?? 'servicepro.tools'); ?></span>
      </div>
    </div>
    <div class="hvac-progress">
      <div class="hvac-progress-track">
        <div class="hvac-progress-fill" id="hvac_pf_<?php echo esc_attr($wid); ?>"></div>
      </div>
      <div class="hvac-progress-label" id="hvac_pl_<?php echo esc_attr($wid); ?>">0 / <?php echo $total_items; ?> items</div>
    </div>
  </div>

  <div class="hvac-card">
    <div class="hvac-section-label">▸ Job Information</div>
    <?php if ($client_source !== 'none'): ?>
    <div class="hvac-client-select">
      <label for="hvac_client_search_<?php echo esc_attr($wid); ?>">Client</label>
      <input type="search" id="hvac_client_search_<?php echo esc_attr($wid); ?>" placeholder="Search clients (3+ characters)" autocomplete="off">
      <select id="hvac_client_select_<?php echo esc_attr($wid); ?>"
              onchange="HVACChecklist._onClientSelect('<?php echo esc_attr($wid); ?>')">
        <option value="">— Select Client —</option>
      </select>
    </div>
    <?php endif; ?>
    <div class="hvac-job-grid">
      <div class="hvac-job-field"><label>Property / Address</label><input type="text" id="hvac_ji_property_<?php echo esc_attr($wid); ?>" placeholder="Enter property name or address" value="<?php echo esc_attr($prefill_property); ?>"></div>
      <div class="hvac-job-field"><label>Date of Service</label><input type="date" id="hvac_ji_date_<?php echo esc_attr($wid); ?>"></div>
      <div class="hvac-job-field"><label>Technician Name</label><input type="text" id="hvac_ji_tech_<?php echo esc_attr($wid); ?>" placeholder="Full name" value="<?php echo esc_attr($tech_name); ?>"<?php echo $tech_readonly; ?>></div>
      <div class="hvac-job-field"><label>Work Order #</label><input type="text" id="hvac_ji_wo_<?php echo esc_attr($wid); ?>" placeholder="&mdash;" value="<?php echo esc_attr($wo_value); ?>"<?php echo $wo_readonly; ?>></div>
      <div class="hvac-job-field"><label>Contract #</label><input type="text" id="hvac_ji_contract_<?php echo esc_attr($wid); ?>" placeholder="&mdash;" value="<?php echo esc_attr($contract_value); ?>"></div>
      <div class="hvac-job-field"><label>Visit Type</label>
        <select id="hvac_ji_visit_<?php echo esc_attr($wid); ?>">
          <option value="">Select...</option>
          <option>Quarterly</option>
          <option>Semi-Annual</option>
          <option>Annual</option>
          <option>Follow-Up</option>
          <option>Emergency</option>
        </select>
      </div>
    </div>
  </div>

  <div class="hvac-card">
    <button class="hvac-scope-toggle" onclick="HVACChecklist.toggleScope(this)">
      ▸ Scope of Service — Each Visit Includes
      <span class="hvac-arrow">▾</span>
    </button>
    <div class="hvac-scope-body">
      <div class="hvac-scope-grid">
        <?php foreach ($item_labels as $label): ?>
        <div class="hvac-scope-item"><span class="hvac-tick">✓</span><span><?php echo esc_html($label); ?></span></div>
        <?php endforeach; ?>
      </div>
      <div class="hvac-coil-note">* Evaporator coil scope: Surface-level cleaning of accessible coil only. This is NOT a deep clean. Deep cleaning requires additional labor and is billed separately.</div>
    </div>
  </div>

  <div class="hvac-units-label">
    ▸ Unit-by-Unit Service Checklist
    <?php if ($allow_add_remove): ?>
    <button type="button" class="hvac-btn-add-unit" id="hvac_add_unit_<?php echo esc_attr($wid); ?>"
            onclick="HVACChecklist.addUnit('<?php echo esc_attr($wid); ?>')" title="Add Unit">+ Add Unit</button>
    <?php endif; ?>
  </div>
  <div class="hvac-units-container" id="hvac_units_<?php echo esc_attr($wid); ?>"></div>

  <div class="hvac-card">
    <div class="hvac-section-label">? Final Sign-Off</div>
    <div class="hvac-signoff-grid">
      <label class="hvac-signoff-item"><input type="checkbox" onchange="HVACChecklist.toggleSignoff(this)"><span>All units serviced and checklist complete</span></label>
      <label class="hvac-signoff-item"><input type="checkbox" onchange="HVACChecklist.toggleSignoff(this)"><span>All filters replaced</span></label>
      <label class="hvac-signoff-item"><input type="checkbox" onchange="HVACChecklist.toggleSignoff(this)"><span>Service report prepared</span></label>
      <label class="hvac-signoff-item"><input type="checkbox" onchange="HVACChecklist.toggleSignoff(this)"><span>No units require follow-up</span></label>
      <label class="hvac-signoff-item"><input type="checkbox" onchange="HVACChecklist.toggleSignoff(this)"><span>Follow-up required &mdash; see notes</span></label>
      <label class="hvac-signoff-item"><input type="checkbox" onchange="HVACChecklist.toggleSignoff(this)"><span>Quote to follow for additional work</span></label>
    </div>
    <div class="hvac-sig-row">
      <div class="hvac-sig-block">
        <label>Technician Signature</label>
        <input class="hvac-sig-line" type="text" placeholder="Sign here" id="hvac_tech_sig_<?php echo esc_attr($wid); ?>">
        <div class="hvac-sig-date">Date: <input type="date" id="hvac_tech_sig_date_<?php echo esc_attr($wid); ?>"></div>
      </div>
      <div class="hvac-sig-block">
        <label>Client / Authorized Rep Signature</label>
        <input class="hvac-sig-line" type="text" placeholder="Sign here" id="hvac_client_sig_<?php echo esc_attr($wid); ?>">
        <div class="hvac-sig-date">Date: <input type="date" id="hvac_client_sig_date_<?php echo esc_attr($wid); ?>"></div>
      </div>
    </div>
    <div class="hvac-disclaimer">Technician signature confirms all items above were inspected and serviced. Client/rep signature confirms work completed to satisfaction.</div>
  </div>

  <div id="hvac_submit_banner_<?php echo esc_attr($wid); ?>"
       style="display:none;margin:0 0 10px;padding:12px 16px;border-radius:10px;font-size:13px;line-height:1.5;font-family:Arial,sans-serif;">
  </div>

  <div class="hvac-action-bar">
    <button class="hvac-btn hvac-btn-secondary" onclick="HVACChecklist.clearAll('<?php echo esc_js($storage_key); ?>')">Clear All</button>
    <button class="hvac-btn hvac-btn-secondary" onclick="window.print()">🖨 Print</button>
    <button class="hvac-btn hvac-btn-submit" id="hvac_submit_btn_<?php echo esc_attr($wid); ?>"
      onclick="HVACChecklist.submitREST('<?php echo esc_js($wid); ?>','<?php echo esc_js($storage_key); ?>')">
      ✉ Submit Report
    </button>
    <button class="hvac-btn hvac-btn-primary" onclick="HVACChecklist.expandAll('<?php echo esc_attr($wid); ?>')">Expand All</button>
  </div>

</div>
        <?php
        return ob_get_clean();
    }

    public static function enqueue_assets() {
        global $post;
        if (!is_a($post, 'WP_Post')) {
            return;
        }

        // has_shortcode() is false for unregistered tags, so a disabled module loads nothing.
        $has_form = false;
        foreach (['hvac_checklist', 'hvac_field_checklist_10', 'hvac_field_checklist_52'] as $tag) {
            if (has_shortcode($post->post_content, $tag)) {
                $has_form = true;
                break;
            }
        }
        if (!$has_form) {
            return;
        }

        $css_file = SERVICEOS_IP_PATH . 'assets/css/checklist.css';
        wp_enqueue_style(
            'hvac-checklist',
            SERVICEOS_IP_URL . 'assets/css/checklist.css',
            [],
            file_exists($css_file) ? filemtime($css_file) : SERVICEOS_IP_VERSION
        );

        $core_file = SERVICEOS_IP_PATH . 'assets/js/checklist-core.js';
        wp_enqueue_script(
            'hvac-checklist-core',
            SERVICEOS_IP_URL . 'assets/js/checklist-core.js',
            [],
            file_exists($core_file) ? filemtime($core_file) : SERVICEOS_IP_VERSION,
            true
        );

        $init_file = SERVICEOS_IP_PATH . 'assets/js/checklist-init.js';
        wp_enqueue_script(
            'hvac-checklist-init',
            SERVICEOS_IP_URL . 'assets/js/checklist-init.js',
            ['hvac-checklist-core'],
            file_exists($init_file) ? filemtime($init_file) : SERVICEOS_IP_VERSION,
            true
        );

        self::localize_checklist_script();
    }

    /**
     * Nonce the public checklist script sends as X-WP-Nonce.
     * The shortcode also prints the same wp_rest nonce on data-nonce.
     */
    public static function localize_checklist_script() {
        wp_localize_script('hvac-checklist-core', 'HVACChecklistConfig', [
            'restUrl'         => rest_url('crm/v1/hvac/checklist-submit'),
            'restNonce'       => wp_create_nonce('wp_rest'),
            'clientSearchUrl' => rest_url('crm/v1/hvac/client-search'),
            'businessId'      => (int) get_option('service_os_crm_business_id', 0),
        ]);
    }

    public static function handle_submission($request) {
        $limited = self::enforce_rate_limit('hvac_submit', self::SUBMIT_LIMIT, self::SUBMIT_WINDOW);
        if ($limited !== true) {
            return $limited;
        }
        $nonce = self::verify_submit_nonce($request);
        if (is_wp_error($nonce)) {
            return $nonce;
        }

        $params = $request->get_json_params();
        if (!$params) {
            $raw = $request->get_body();
            $params = json_decode($raw, true);
        }
        if (!$params || !is_array($params)) {
            return new \WP_Error('rest_invalid_json', 'No checklist data received.', ['status' => 400]);
        }

        $submission_id = self::save_submission($params);
        if (!$submission_id) {
            return new \WP_Error('rest_save_failed', 'Failed to save submission.', ['status' => 500]);
        }

        $deal_id = self::register_equipment_and_create_deal($params, $submission_id);

        Email::send($params);

        $response = [
            'success'       => true,
            'message'       => 'Report submitted successfully.',
            'submission_id' => $submission_id,
        ];
        if ($deal_id) {
            $response['deal_id'] = $deal_id;
        }

        return rest_ensure_response($response);
    }

    /**
     * Logged-in administrators only. Anonymous callers get 401; authenticated
     * callers without SUBMISSIONS_CAPABILITY get 403.
     *
     * @param mixed $request Unused. Present so WordPress can pass the REST request.
     * @return true|\WP_Error
     */
    public static function can_read_submissions($request = null) {
        unset($request);
        if (!is_user_logged_in()) {
            return new \WP_Error(
                'rest_not_logged_in',
                'Authentication required.',
                ['status' => 401]
            );
        }
        if (!current_user_can(self::SUBMISSIONS_CAPABILITY)) {
            return new \WP_Error(
                'rest_forbidden',
                'Sorry, you are not allowed to view checklist submissions.',
                ['status' => 403]
            );
        }
        return true;
    }

    public static function handle_get_submissions($request) {
        $paging = self::submission_pagination($request);
        if (is_wp_error($paging)) {
            return $paging;
        }
        list($page, $per_page) = $paging;
        $offset = ($page - 1) * $per_page;

        $empty = [
            'data'     => [],
            'total'    => 0,
            'page'     => $page,
            'per_page' => $per_page,
        ];

        global $wpdb;
        $wpdb->suppress_errors(true);

        $table = $wpdb->prefix . 'hvac_submissions';
        $clients_table = $wpdb->prefix . 'crm_clients';
        $select = self::submission_select_sql($table);
        if ($select === '' || !self::table_exists($clients_table)) {
            $wpdb->suppress_errors(false);
            return rest_ensure_response($empty);
        }

        $business_id = self::site_business_id();
        $where = self::submission_scope_sql();
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$table} s
             LEFT JOIN {$clients_table} c ON s.client_id = c.id
             WHERE {$where}",
            $business_id,
            $business_id
        ));

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT {$select}, u.display_name AS technician_name
             FROM {$table} s
             LEFT JOIN {$wpdb->users} u ON s.technician_id = u.ID
             LEFT JOIN {$clients_table} c ON s.client_id = c.id
             WHERE {$where}
             ORDER BY s.created_at DESC
             LIMIT %d OFFSET %d",
            $business_id,
            $business_id,
            $per_page,
            $offset
        ));

        $wpdb->suppress_errors(false);

        $data = self::shape_submission_rows($rows);

        return rest_ensure_response([
            'data'     => $data,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $per_page,
        ]);
    }

    public static function handle_get_submission_detail($request) {
        $submission_id = absint($request->get_param('id'));
        if ($submission_id === 0) {
            return new \WP_Error('rest_not_found', 'Submission not found.', ['status' => 404]);
        }

        global $wpdb;
        $wpdb->suppress_errors(true);

        $table = $wpdb->prefix . 'hvac_submissions';
        $clients_table = $wpdb->prefix . 'crm_clients';
        $select = self::submission_select_sql($table);
        if ($select === '' || !self::table_exists($clients_table)) {
            $wpdb->suppress_errors(false);
            return new \WP_Error('rest_not_found', 'Submission not found.', ['status' => 404]);
        }

        $business_id = self::site_business_id();
        $where = self::submission_scope_sql();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT {$select}, u.display_name AS technician_name
             FROM {$table} s
             LEFT JOIN {$wpdb->users} u ON s.technician_id = u.ID
             LEFT JOIN {$clients_table} c ON s.client_id = c.id
             WHERE s.id = %d AND {$where}",
            $submission_id,
            $business_id,
            $business_id
        ));

        if (!$row) {
            $wpdb->suppress_errors(false);
            return new \WP_Error('rest_not_found', 'Submission not found.', ['status' => 404]);
        }

        $shaped = self::shape_submission_rows([$row]);
        $submission = $shaped[0];
        $submission['units'] = self::child_rows(
            $wpdb->prefix . 'hvac_unit_items',
            $submission_id,
            self::UNIT_COLUMNS,
            'unit_number'
        );
        $submission['signoffs'] = self::child_rows(
            $wpdb->prefix . 'hvac_signoffs',
            $submission_id,
            self::SIGNOFF_COLUMNS,
            'id'
        );

        $wpdb->suppress_errors(false);

        return rest_ensure_response($submission);
    }

    const CLIENT_SEARCH_MIN_LENGTH = 3;
    const CLIENT_SEARCH_LIMIT = 30;
    const CLIENT_SEARCH_WINDOW = 300;
    const SUBMIT_LIMIT = 5;
    const SUBMIT_WINDOW = 600;

    public static function handle_client_search($request) {
        $limited = self::enforce_rate_limit('hvac_client_search', self::CLIENT_SEARCH_LIMIT, self::CLIENT_SEARCH_WINDOW);
        if ($limited !== true) {
            return $limited;
        }

        $q = sanitize_text_field($request->get_param('q') ?? '');
        $length = function_exists('mb_strlen') ? mb_strlen($q) : strlen($q);
        if ($length < self::CLIENT_SEARCH_MIN_LENGTH) {
            return new \WP_Error(
                'rest_invalid_param',
                'Search query must be at least 3 characters.',
                ['status' => 400]
            );
        }

        global $wpdb;
        $business_id = (int) get_option('service_os_crm_business_id', 0);
        $clients_table = $wpdb->prefix . 'crm_clients';
        if (!self::public_clients_table_ready($clients_table)) {
            return rest_ensure_response([]);
        }

        $previous = $wpdb->suppress_errors(true);
        $columns = $wpdb->get_col('SHOW COLUMNS FROM `' . $clients_table . '`');
        $wpdb->suppress_errors($previous);
        if (!is_array($columns)) {
            $columns = [];
        }

        $search_columns = [];
        foreach (['first_name', 'last_name', 'company_name', 'company'] as $col) {
            if (in_array($col, $columns, true)) {
                $search_columns[] = $col;
            }
        }
        if (empty($search_columns)) {
            return rest_ensure_response([]);
        }

        $like = '%' . $wpdb->esc_like($q) . '%';
        $where = [];
        $args = [$business_id];
        foreach ($search_columns as $col) {
            $where[] = '`' . $col . '` LIKE %s';
            $args[] = $like;
        }
        $select_columns = array_merge(['id'], $search_columns);
        $select = implode(', ', array_map(function ($col) {
            return '`' . $col . '`';
        }, $select_columns));
        $order = '`' . $select_columns[0] . '`';
        if (in_array('last_name', $search_columns, true) && in_array('first_name', $search_columns, true)) {
            $order = '`last_name`, `first_name`';
        }

        $sql = "SELECT {$select}
                FROM {$clients_table}
                WHERE `business_id` = %d
                  AND (" . implode(' OR ', $where) . ")
                ORDER BY {$order}
                LIMIT 10";
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args));

        $results = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = is_array($row) ? $row : (array) $row;
            $name = self::client_display_name($row);
            if ($name === '' || !isset($row['id'])) {
                continue;
            }
            $results[] = [
                'id'   => (int) $row['id'],
                'name' => $name,
            ];
        }

        return rest_ensure_response($results);
    }

    /**
     * Public form endpoints are limited per connecting address.
     * REMOTE_ADDR is used on purpose; forwarded headers can be spoofed to reset the bucket.
     *
     * @return true|\WP_REST_Response
     */
    private static function enforce_rate_limit($bucket, $max, $window) {
        $ip = self::request_ip();
        $blog = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        $key = 'hvac_rl_' . preg_replace('/[^a-z0-9_]/i', '', (string) $bucket) . '_' . md5($blog . '|' . $ip);
        $now = time();
        $state = get_transient($key);
        if (!is_array($state) || empty($state['reset']) || (int) $state['reset'] <= $now) {
            $state = [
                'count' => 0,
                'reset' => $now + (int) $window,
            ];
        }
        if ((int) $state['count'] >= (int) $max) {
            $retry = max(1, (int) $state['reset'] - $now);
            $response = new \WP_REST_Response([
                'code'    => 'rest_rate_limited',
                'message' => 'Too many requests. Please try again later.',
                'data'    => ['status' => 429],
            ], 429);
            $response->header('Retry-After', (string) $retry);
            return $response;
        }
        $state['count'] = (int) $state['count'] + 1;
        set_transient($key, $state, max(1, (int) $state['reset'] - $now));
        return true;
    }

    private static function verify_submit_nonce($request) {
        $nonce = $request->get_header('X-WP-Nonce');
        if (!is_string($nonce) || $nonce === '' || !wp_verify_nonce($nonce, 'wp_rest')) {
            return new \WP_Error(
                'rest_forbidden',
                'Invalid or missing nonce.',
                ['status' => 403]
            );
        }
        return true;
    }

    private static function request_ip() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
        $ip = sanitize_text_field($remote);
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '0.0.0.0';
        }
        return $ip;
    }

    private static function client_display_name(array $row) {
        $first = trim((string) ($row['first_name'] ?? ''));
        $last = trim((string) ($row['last_name'] ?? ''));
        $name = trim($first . ' ' . $last);
        if ($name !== '') {
            return $name;
        }
        $company = trim((string) ($row['company_name'] ?? ($row['company'] ?? '')));
        return $company;
    }

    private static function public_clients_table_ready($table) {
        global $wpdb;
        if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }
        $previous = $wpdb->suppress_errors(true);
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        $wpdb->suppress_errors($previous);
        return $found === $table;
    }

    private static function register_equipment_and_create_deal($payload, $submission_id) {
        global $wpdb;
        $business_id = (int) get_option('service_os_crm_business_id', 0);

        $units = $payload['units'] ?? [];

        foreach ($units as $unit) {
            $serial = sanitize_text_field($unit['serial_number'] ?? '');
            if (empty($serial)) {
                continue;
            }

            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}crm_resources
                 WHERE business_id = %d AND title = %s AND type = 'equipment'",
                $business_id, $serial
            ));

            if (!$existing) {
                require_once WP_PLUGIN_DIR . '/service-os-crm/src/Models/class-resource.php';
                require_once WP_PLUGIN_DIR . '/service-os-crm/src/Repositories/class-resource-repository.php';

                $resource = new \Service_OS_CRM\Models\Resource();
                $resource->business_id   = $business_id;
                $resource->client_id     = !empty($payload['client_id']) ? absint($payload['client_id']) : null;
                $resource->title         = $serial;
                $resource->type          = 'equipment';
                $resource->external_url  = '';
                $resource->attachment_id = null;

                $repo = new \Service_OS_CRM\Repositories\Resource_Repository();
                $repo->create($resource);
            }
        }

        $pipeline = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}crm_pipelines
             WHERE business_id = %d AND name = %s",
            $business_id, Seeder::SERVICE_PIPELINE_NAME
        ));

        if (!$pipeline) {
            return null;
        }

        $first_stage = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}crm_pipeline_stages
             WHERE pipeline_id = %d ORDER BY stage_order ASC LIMIT 1",
            $pipeline->id
        ));

        if (!$first_stage) {
            return null;
        }

        require_once WP_PLUGIN_DIR . '/service-os-crm/src/Models/class-deal.php';
        require_once WP_PLUGIN_DIR . '/service-os-crm/src/Repositories/class-deal-repository.php';

        $deal = new \Service_OS_CRM\Models\Deal();
        $deal->business_id = $business_id;
        $deal->client_id   = !empty($payload['client_id']) ? absint($payload['client_id']) : null;
        $deal->pipeline_id = (int) $pipeline->id;
        $deal->stage_id    = (int) $first_stage->id;
        $deal->title       = sanitize_text_field(
            ($payload['ji_wo'] ?? 'Checklist') . ' — Submission #' . $submission_id
        );
        $deal->value       = 0;
        $deal->status      = 'lead';
        $deal->milestone   = 0;
        $deal->notes       = 'Generated from HVAC Field Checklist submission #' . $submission_id;

        $repo = new \Service_OS_CRM\Repositories\Deal_Repository();
        return $repo->create($deal);
    }

    public static function create_tables() {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $tables = [
            self::submissions_table_sql(),
            self::unit_items_table_sql(),
            self::signoffs_table_sql(),
        ];

        dbDelta($tables);
    }

    const SCHEMA_VERSION = 2;

    public static function maybe_migrate_tables() {
        $current = (int) get_option('hvac_schema_version', 1);
        if ($current >= self::SCHEMA_VERSION) {
            return;
        }

        global $wpdb;

        $sub_table = $wpdb->prefix . 'hvac_submissions';
        $items_table = $wpdb->prefix . 'hvac_unit_items';

        if ($current < 2) {
            $wpdb->suppress_errors(true);
            $cols = $wpdb->get_col("SHOW COLUMNS FROM {$sub_table}");
            $sub_migrations = [
                'ji_property' => "ALTER TABLE {$sub_table} ADD COLUMN ji_property VARCHAR(255) DEFAULT NULL AFTER ji_wo",
                'ji_date'     => "ALTER TABLE {$sub_table} ADD COLUMN ji_date DATE DEFAULT NULL AFTER ji_property",
                'ji_tech'     => "ALTER TABLE {$sub_table} ADD COLUMN ji_tech VARCHAR(255) DEFAULT NULL AFTER ji_date",
                'ji_visit'    => "ALTER TABLE {$sub_table} ADD COLUMN ji_visit VARCHAR(100) DEFAULT NULL AFTER ji_tech",
            ];
            foreach ($sub_migrations as $col => $sql) {
                if (!in_array($col, $cols, true)) {
                    $wpdb->query($sql);
                }
            }

            $icols = $wpdb->get_col("SHOW COLUMNS FROM {$items_table}");
            $items_migrations = [
                'sup'    => "ALTER TABLE {$items_table} ADD COLUMN sup VARCHAR(20) DEFAULT '' AFTER checks_json",
                'ret'    => "ALTER TABLE {$items_table} ADD COLUMN ret VARCHAR(20) DEFAULT '' AFTER sup",
                'dt'     => "ALTER TABLE {$items_table} ADD COLUMN dt VARCHAR(20) DEFAULT '' AFTER ret",
                'fs'     => "ALTER TABLE {$items_table} ADD COLUMN fs VARCHAR(50) DEFAULT '' AFTER dt",
                'notes'  => "ALTER TABLE {$items_table} ADD COLUMN notes TEXT AFTER fs",
                'init'   => "ALTER TABLE {$items_table} ADD COLUMN init VARCHAR(10) DEFAULT '' AFTER notes",
                'status' => "ALTER TABLE {$items_table} ADD COLUMN status VARCHAR(20) DEFAULT '' AFTER init",
            ];
            foreach ($items_migrations as $col => $sql) {
                if (!in_array($col, $icols, true)) {
                    $wpdb->query($sql);
                }
            }
            $wpdb->suppress_errors(false);
        }

        $wpdb->suppress_errors(false);

        self::update_schema_version(self::SCHEMA_VERSION);

        error_log('[HVAC] Schema migrated to v' . self::SCHEMA_VERSION);
    }

    private static function update_schema_version($version) {
        update_option('hvac_schema_version', $version);
    }

    /**
     * hvac_submissions has client_id and no business_id. Scope through
     * crm_clients.business_id for the site option service_os_crm_business_id
     * (the same option the harness uses; the CRM has no per-user business).
     *
     * A submission with no client_id has no tenant key. When that option is a
     * positive id, those rows are treated as belonging to the one configured
     * site business. They are not returned when the option is unset.
     * A client_id that points at another business, or at a missing client, is
     * outside scope. If crm_clients is missing there is no safe relation, so
     * callers get an empty list or a 404 rather than an unscoped dump.
     */
    private static function submission_scope_sql() {
        return '(c.business_id = %d OR ((s.client_id IS NULL OR s.client_id = 0) AND %d > 0))';
    }

    private static function site_business_id() {
        return (int) get_option('service_os_crm_business_id', 0);
    }

    /**
     * @param mixed $request
     * @return array{0:int,1:int}|\WP_Error
     */
    private static function submission_pagination($request) {
        $page = self::read_positive_int(
            $request->get_param('page'),
            1,
            null
        );
        if (is_wp_error($page)) {
            return $page;
        }
        $per_page = self::read_positive_int(
            $request->get_param('per_page'),
            self::SUBMISSIONS_PER_PAGE_DEFAULT,
            self::SUBMISSIONS_PER_PAGE_MAX
        );
        if (is_wp_error($per_page)) {
            return $per_page;
        }
        return [$page, $per_page];
    }

    /**
     * @param mixed $value
     * @param int $default
     * @param int|null $cap
     * @return int|\WP_Error
     */
    private static function read_positive_int($value, $default, $cap) {
        if ($value === null || $value === '') {
            $n = (int) $default;
        } elseif (is_int($value) || (is_string($value) && preg_match('/^[1-9][0-9]*$/', $value))) {
            $n = (int) $value;
        } else {
            return new \WP_Error(
                'rest_invalid_param',
                'page and per_page must be positive integers.',
                ['status' => 400]
            );
        }
        if ($n < 1) {
            return new \WP_Error(
                'rest_invalid_param',
                'page and per_page must be positive integers.',
                ['status' => 400]
            );
        }
        if ($cap !== null && $n > $cap) {
            $n = (int) $cap;
        }
        return $n;
    }

    private static function submission_select_sql($table) {
        $existing = self::table_columns($table);
        $parts = [];
        foreach (self::SUBMISSION_COLUMNS as $col) {
            if ($col === 'raw_json') {
                continue;
            }
            if (in_array($col, $existing, true)) {
                $parts[] = 's.`' . $col . '`';
            }
        }
        if (!in_array('s.`id`', $parts, true)) {
            return '';
        }
        return implode(', ', $parts);
    }

    private static function child_rows($table, $submission_id, array $allow, $order_column) {
        global $wpdb;
        if (!self::table_exists($table)) {
            return [];
        }
        $existing = self::table_columns($table);
        $cols = [];
        foreach ($allow as $col) {
            if ($col === 'raw_json') {
                continue;
            }
            if (in_array($col, $existing, true)) {
                $cols[] = $col;
            }
        }
        if (empty($cols)) {
            return [];
        }
        $select = implode(', ', array_map(function ($col) {
            return '`' . $col . '`';
        }, $cols));
        $order = in_array($order_column, $cols, true) ? ' ORDER BY `' . $order_column . '`' : '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT {$select} FROM {$table} WHERE submission_id = %d{$order}",
            $submission_id
        ));
        return self::project_rows($rows, $cols);
    }

    private static function shape_submission_rows($rows) {
        $raw = self::as_rows($rows);
        $projected = self::project_rows($rows, self::SUBMISSION_COLUMNS);
        $always = [
            'id', 'ji_property', 'ji_date', 'ji_contract', 'ji_wo', 'ji_tech',
            'ji_visit', 'property_address', 'technician_id', 'client_id', 'created_at',
        ];
        foreach ($projected as $i => $item) {
            $source = isset($raw[$i]) ? $raw[$i] : [];
            if (isset($source['technician_name']) && $source['technician_name'] !== null) {
                $item['technician_name'] = (string) $source['technician_name'];
            } else {
                $item['technician_name'] = '';
            }
            foreach ($always as $key) {
                if (!array_key_exists($key, $item)) {
                    $item[$key] = null;
                }
            }
            unset($item['raw_json']);
            $projected[$i] = $item;
        }
        return $projected;
    }

    private static function project_rows($rows, array $allow) {
        $out = [];
        foreach (self::as_rows($rows) as $row) {
            $item = [];
            foreach ($allow as $col) {
                if ($col === 'raw_json') {
                    continue;
                }
                if (array_key_exists($col, $row)) {
                    $item[$col] = $row[$col];
                }
            }
            unset($item['raw_json']);
            $out[] = $item;
        }
        return $out;
    }

    private static function as_rows($rows) {
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = is_array($row) ? $row : (array) $row;
        }
        return $out;
    }

    private static function table_exists($table) {
        global $wpdb;
        if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return false;
        }
        $previous = $wpdb->suppress_errors(true);
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        $wpdb->suppress_errors($previous);
        return $found === $table;
    }

    private static function table_columns($table) {
        global $wpdb;
        if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            return [];
        }
        $previous = $wpdb->suppress_errors(true);
        $cols = $wpdb->get_col('SHOW COLUMNS FROM `' . $table . '`');
        $wpdb->suppress_errors($previous);
        if (!is_array($cols)) {
            return [];
        }
        $safe = [];
        foreach ($cols as $col) {
            $col = (string) $col;
            if ($col === 'raw_json') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9_]+$/', $col)) {
                $safe[] = $col;
            }
        }
        return $safe;
    }

    private static function submissions_table_sql() {
        global $wpdb;
        $table = $wpdb->prefix . 'hvac_submissions';

        return "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ji_contract VARCHAR(100) DEFAULT NULL,
            ji_wo VARCHAR(100) DEFAULT NULL,
            ji_property VARCHAR(255) DEFAULT NULL,
            ji_date DATE DEFAULT NULL,
            ji_tech VARCHAR(255) DEFAULT NULL,
            ji_visit VARCHAR(100) DEFAULT NULL,
            technician_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            client_id BIGINT(20) UNSIGNED DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) {$wpdb->get_charset_collate()}";
    }

    private static function unit_items_table_sql() {
        global $wpdb;
        $table = $wpdb->prefix . 'hvac_unit_items';

        $parent = $wpdb->prefix . 'hvac_submissions';

        return "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            submission_id BIGINT(20) UNSIGNED NOT NULL,
            unit_number INT NOT NULL DEFAULT 0,
            equipment_type VARCHAR(100) DEFAULT '',
            serial_number VARCHAR(100) DEFAULT '',
            model_number VARCHAR(100) DEFAULT '',
            checks_json LONGTEXT,
            sup VARCHAR(20) DEFAULT '',
            ret VARCHAR(20) DEFAULT '',
            dt VARCHAR(20) DEFAULT '',
            fs VARCHAR(50) DEFAULT '',
            notes TEXT,
            init VARCHAR(10) DEFAULT '',
            status VARCHAR(20) DEFAULT '',
            PRIMARY KEY (id),
            KEY idx_submission_id (submission_id),
            KEY idx_serial_number (serial_number),
            CONSTRAINT fk_hvac_units_submission
                FOREIGN KEY (submission_id) REFERENCES {$parent}(id)
                ON DELETE CASCADE
        ) {$wpdb->get_charset_collate()}";
    }

    private static function signoffs_table_sql() {
        global $wpdb;
        $table = $wpdb->prefix . 'hvac_signoffs';
        $parent = $wpdb->prefix . 'hvac_submissions';

        return "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            submission_id BIGINT(20) UNSIGNED NOT NULL,
            signoff_type VARCHAR(50) DEFAULT '',
            printed_name VARCHAR(255) DEFAULT '',
            signature_data LONGTEXT,
            signed_at DATETIME DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_submission_id (submission_id),
            CONSTRAINT fk_hvac_signoffs_submission
                FOREIGN KEY (submission_id) REFERENCES {$parent}(id)
                ON DELETE CASCADE
        ) {$wpdb->get_charset_collate()}";
    }

    private static function save_submission($payload) {
        global $wpdb;

        $wpdb->suppress_errors(true);

        $table = $wpdb->prefix . 'hvac_submissions';
        $existing_cols = $wpdb->get_col("SHOW COLUMNS FROM {$table}");

        $all_fields = [
            'ji_contract'       => sanitize_text_field($payload['ji_contract'] ?? ''),
            'ji_wo'             => sanitize_text_field($payload['ji_wo'] ?? ''),
            'ji_property'       => sanitize_text_field($payload['ji_property'] ?? ''),
            'ji_date'           => sanitize_text_field($payload['ji_date'] ?? ''),
            'ji_tech'           => sanitize_text_field($payload['ji_tech'] ?? ''),
            'ji_visit'          => sanitize_text_field($payload['ji_visit'] ?? ''),
            'technician_id'     => absint($payload['technician_id'] ?: get_current_user_id()),
            'client_id'         => !empty($payload['client_id']) ? absint($payload['client_id']) : null,
            'created_at'        => current_time('mysql'),
            'uuid'              => wp_generate_uuid4(),
            'property_address'  => sanitize_text_field($payload['ji_property'] ?? ''),
            'date_of_service'   => sanitize_text_field($payload['ji_date'] ?? ''),
            'technician_name'   => sanitize_text_field($payload['ji_tech'] ?? ''),
            'work_order'        => sanitize_text_field($payload['ji_wo'] ?? ''),
            'contract_number'   => sanitize_text_field($payload['ji_contract'] ?? ''),
            'visit_type'        => sanitize_text_field($payload['ji_visit'] ?? ''),
            'raw_json'          => json_encode($payload),
        ];

        $data = [];
        $formats = [];
        foreach ($all_fields as $col => $val) {
            if (in_array($col, $existing_cols, true)) {
                $data[$col] = $val;
                $formats[] = ($col === 'technician_id' || $col === 'client_id') ? '%d' : '%s';
            }
        }

        $result = $wpdb->insert($table, $data, $formats);

        if (!$result) {
            error_log('HVAC Submission Error: ' . $wpdb->last_error);
            $wpdb->suppress_errors(false);
            return false;
        }

        $submission_id = $wpdb->insert_id;

        error_log('[HVAC] Submission #' . $submission_id . ' saved. WO: ' . ($payload['ji_wo'] ?? '') . ', Property: ' . ($payload['ji_property'] ?? ''));

        if (!empty($payload['units'])) {
            $items_table = $wpdb->prefix . 'hvac_unit_items';
            $items_cols = $wpdb->get_col("SHOW COLUMNS FROM {$items_table}");

            foreach ($payload['units'] as $unit) {
                $all_unit_fields = [
                    'submission_id'   => $submission_id,
                    'unit_number'     => intval($unit['unit_number'] ?? 0),
                    'item_index'      => 0,
                    'checked'         => 0,
                    'equipment_type'  => sanitize_text_field($unit['equipment_type'] ?? ''),
                    'serial_number'   => sanitize_text_field($unit['serial_number'] ?? ''),
                    'model_number'    => sanitize_text_field($unit['model_number'] ?? ''),
                    'checks_json'     => is_array($unit['checks_json'] ?? null)
                        ? json_encode($unit['checks_json'])
                        : sanitize_textarea_field($unit['checks_json'] ?? ''),
                    'sup'             => sanitize_text_field($unit['sup'] ?? ''),
                    'ret'             => sanitize_text_field($unit['ret'] ?? ''),
                    'dt'              => sanitize_text_field($unit['dt'] ?? ''),
                    'fs'              => sanitize_text_field($unit['fs'] ?? ''),
                    'supply_temp'     => sanitize_text_field($unit['sup'] ?? ''),
                    'return_temp'     => sanitize_text_field($unit['ret'] ?? ''),
                    'delta_t'         => sanitize_text_field($unit['dt'] ?? ''),
                    'filter_size'     => sanitize_text_field($unit['fs'] ?? ''),
                    'notes'           => sanitize_textarea_field($unit['notes'] ?? ''),
                    'init'            => sanitize_text_field($unit['init'] ?? ''),
                    'status'          => sanitize_text_field($unit['status'] ?? ''),
                ];

                $u_data = [];
                $u_formats = [];
                foreach ($all_unit_fields as $col => $val) {
                    if (in_array($col, $items_cols, true)) {
                        $u_data[$col] = $val;
                        $u_formats[] = (in_array($col, ['submission_id', 'unit_number', 'item_index', 'checked'])) ? '%d' : '%s';
                    }
                }

                $wpdb->insert($items_table, $u_data, $u_formats);
            }
        }

        if (!empty($payload['signoffs'])) {
            $signoffs_table = $wpdb->prefix . 'hvac_signoffs';
            $signoffs_cols = $wpdb->get_col("SHOW COLUMNS FROM {$signoffs_table}");

            foreach ($payload['signoffs'] as $so) {
                $all_so_fields = [
                    'submission_id'  => $submission_id,
                    'item_label'     => sanitize_text_field($so['label'] ?? $so['printed_name'] ?? ''),
                    'checked'        => ($so['checked'] ?? false) ? 1 : 0,
                    'signoff_type'   => sanitize_text_field($so['signoff_type'] ?? ''),
                    'printed_name'   => sanitize_text_field($so['printed_name'] ?? ''),
                    'signature_data' => sanitize_textarea_field($so['signature_data'] ?? ''),
                    'signed_at'      => sanitize_text_field($so['signed_at'] ?? current_time('mysql')),
                ];

                $s_data = [];
                $s_formats = [];
                foreach ($all_so_fields as $col => $val) {
                    if (in_array($col, $signoffs_cols, true)) {
                        $s_data[$col] = $val;
                        $s_formats[] = (in_array($col, ['submission_id', 'checked'])) ? '%d' : '%s';
                    }
                }

                $wpdb->insert($signoffs_table, $s_data, $s_formats);
            }
        }

        $wpdb->suppress_errors(false);

        return $submission_id;
    }
}
