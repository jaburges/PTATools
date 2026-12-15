<?php
/** Run locally: php tests/test-selling-access.php */
require_once __DIR__ . '/wp-shim.php';
define('AZURE_PLUGIN_PATH', dirname(__DIR__) . '/Azure Plugin/');
foreach (array('finance-role', 'membership-module', 'auction-module', 'classes-module', 'donations-module', 'orders-reports-module', 'orders-reports-query') as $file) {
    require_once AZURE_PLUGIN_PATH . 'includes/class-' . $file . '.php';
}

class AccessDenied extends RuntimeException {}
class JsonResult extends RuntimeException {}
class WooCommerce {}
class Azure_Auction_Winners_Report {
    public function get_unpaid_auction_order_ids() { return array(68); }
    public function get_te_auction_rows() { return array(array('product_id' => 76)); }
}
function as_user(...$caps) { $GLOBALS['caps'] = $caps; }
function current_user_can($cap) { return in_array($cap, $GLOBALS['caps'], true); }
function get_current_user_id() { return 42; }
function is_admin() { return true; }
function get_post_field($key, $id) { return $key === 'post_author' && $id === 11 ? '42' : ''; }
function esc_html__($text) { return esc_html($text); }
function esc_html_e($text) { echo esc_html($text); }
function esc_attr_e($text) { echo esc_attr($text); }
function _e($text) { echo $text; }
function esc_url($url) { return esc_attr($url); }
function esc_js($value) { return $value; }
function sanitize_key($value) { return $value; }
function sanitize_text_field($value) { return $value; }
function sanitize_textarea_field($value) { return $value; }
function number_format_i18n($n, $decimals) { return number_format($n, $decimals); }
function absint($value) { return abs((int) $value); }
function wp_create_nonce($action) { return $action; }
function wp_nonce_field($action) { echo $action; }
function check_ajax_referer($action) { return true; }
function check_admin_referer($action) { return true; }
function wp_verify_nonce($value, $action) { return $value === $action; }
function get_page_by_path($path) { return null; }
function get_permalink($id) { return 'https://example.test/product/' . $id; }
function wc_get_products($args) { return array_map('wc_get_product', array(11, 12, 13, 14, 15)); }
function wc_price($amount) { return '$' . $amount; }
function checked($value) {}
function wp_die($error, $status = 0) { throw new AccessDenied($error, $status); }
function wp_send_json_error($error, $status = 0) { throw new AccessDenied(json_encode($error), $status); }
function wp_send_json_success($data) { throw new JsonResult(json_encode($data)); }
function wc_get_product($id) {
    if (!in_array($id, array(11, 12, 13, 14, 15), true)) {
        return false;
    }
    return new class($id) {
        private $id;
        public function __construct($id) { $this->id = $id; }
        public function get_id() { return $this->id; }
        public function get_type() { return $this->id === 14 ? 'simple' : 'class'; }
        public function get_status() { return $this->id === 15 ? 'trash' : 'publish'; }
        public function get_name() { return 'Class-' . $this->id; }
        public function get_price() { return 10; }
    };
}
class WC_Order {
    public function get_items() {
        return array_map(function ($id) {
            return new class($id) {
                private $id;
                public function __construct($id) { $this->id = $id; }
                public function get_product_id() { return $this->id; }
                public function get_quantity() { return 2; }
                public function get_total() { return '23.00'; }
            };
        }, array(11, 13, 14));
    }
    public function get_id() { return 579; }
    public function get_order_number() { return 'invoice-579'; }
    public function get_formatted_billing_full_name() { return 'Ada'; }
    public function get_billing_email() { return 'ada@example.test'; }
    public function get_payment_method_title() { return 'Card'; }
    public function get_transaction_id() { return 'txn-579'; }
    public function get_date_created() { return null; }
    public function get_status() { return 'completed'; }
    public function get_total() { return '93.00'; }
    public function get_total_refunded() { return '4.00'; }
    public function get_currency() { return 'USD'; }
}
function wc_get_orders($args) {
    $items = array(new WC_Order());
    return empty($args['paginate']) ? $items : (object) array('orders' => $items, 'max_num_pages' => 1);
}
function render_page($page) {
    ob_start();
    try {
        include AZURE_PLUGIN_PATH . 'admin/' . $page . '-page.php';
        return ob_get_contents();
    } finally {
        ob_end_clean();
        unset($GLOBALS['azure_tab_mode']);
    }
}
function denied($callable) {
    try {
        $callable();
    } catch (AccessDenied $e) {
        return $e->getCode() === 403 || $e->getMessage() === '"Unauthorized"';
    }
    return false;
}
function result($callable) {
    try {
        $callable();
    } catch (JsonResult $e) {
        return json_decode($e->getMessage(), true);
    }
    throw new RuntimeException('Missing JSON response');
}
function module_instance($class) {
    return (new ReflectionClass($class))->newInstanceWithoutConstructor();
}

$t = new TestRunner('Selling task access');
$wpdb = new Fake_WPDB();
$membership = module_instance(Azure_Membership_Module::class);
$auction = module_instance(Azure_Auction_Module::class);
$donations = module_instance(Azure_Donations_Module::class);
$classes = module_instance(Azure_Classes_Module::class);
$reports = module_instance(Azure_Orders_Reports_Module::class);
$_SERVER['REQUEST_METHOD'] = 'GET';

as_user();
$t->check(!Azure_Membership_Module::menu_capability(), 'No implicit roster access');
foreach (array('auction', 'classes', 'reports', 'donations', 'product-fields', 'unknown') as $tab) {
    $t->check(!Azure_Selling_Access::tab_capability($tab), 'No implicit access: ' . $tab);
}
as_user('manage_options');
$t->check(Azure_Membership_Module::can_export() && Azure_Selling_Access::can_run_display() && Azure_Selling_Access::tab_capability('product-fields'), 'Administrator retains configuration and exports');
as_user('manage_woocommerce');
$t->check(Azure_Selling_Access::can_manage_auction() && Azure_Orders_Reports_Module::can_report_orders(), 'Existing shop access');
$t->check(!Azure_Membership_Module::can_review() && !Azure_Donations_Module::can_reconcile() && !Azure_Selling_Access::can_run_display(), 'Shop access is not finance or administrator');
as_user('manage_pta_finance');
$t->check(Azure_Membership_Module::can_review() && Azure_Membership_Module::can_export() && Azure_Donations_Module::current_user_can_manage(), 'Finance retains membership and donations');
$t->check(!Azure_Selling_Access::can_manage_shop(), 'Finance capability alone is not general shop management');

as_user('pta_membership_review');
$t->check(Azure_Membership_Module::can_review() && !Azure_Membership_Module::can_export(), 'Membership review is independent of export');
foreach (array('csv', 'givebacks') as $format) {
    $_GET = array('page' => 'azure-plugin-membership', 'export' => $format);
    $t->check(denied(array($membership, 'maybe_export_csv')), 'Review cannot download ' . $format);
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array('azure_membership_save' => 1);
$t->check(denied(function () { render_page('membership'); }), 'Review cannot change product configuration');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = array();
as_user('pta_membership_export');
$html = render_page('membership');
$t->check(strpos($html, 'export=givebacks') !== false && strpos($html, 'azure-mem-table') === false, 'Export alone does not render all families');

as_user('pta_auction_display');
WP_Shim::$settings['enable_auction'] = 1;
$_GET = array('tab' => 'auction');
$html = render_page('selling');
$t->check(strpos($html, 'azure_auction_display_toggle') !== false && strpos($html, 'azure_auction_extend_all') === false && strpos($html, 'azure_auction_display_layout') === false, 'Operator can run display without layout, bidding or winners controls');
$t->check(strpos($html, 'selling-reports') === false && strpos($html, 'selling-product-fields') === false, 'Navigation only includes allowed tabs');
$_GET['tab'] = 'product-fields';
$t->check(denied(function () { render_page('selling'); }), 'Cross-tab admission denied');
$_POST = array('azure_auction_extend_all' => 1);
$t->check(denied(function () { render_page('auction'); }), 'Display cannot extend auctions');
$t->check(denied(array($auction, 'handle_resend_all_unpaid')), 'Display cannot send invoices');
as_user('pta_auction_manage');
$t->check(Azure_Selling_Access::can_manage_auction() && !Azure_Selling_Access::can_manage_shop(), 'Auction management is not shop administration');
$_POST = array('azure_auction_display_layout' => 1);
$t->check(denied(function () { render_page('auction'); }), 'Manager cannot configure projector layout');
$_POST = array('order_id' => 42, '_wpnonce' => 'azure_auction_resend_invoice_42');
$t->check(denied(array($auction, 'handle_resend_invoice')), 'Manager cannot invoice unrelated orders with a valid nonce');
$_POST = array('product_id' => 42, '_wpnonce' => 'azure_auction_te_runner_up_42');
$t->check(denied(array($auction, 'handle_create_te_runner_up_orders')), 'Manager cannot create orders for unrelated products');

as_user('pta_donations_board');
$_POST = array();
$html = render_page('donations');
$t->check(strpos($html, 'Class competitions') !== false && strpos($html, 'campaign-form') === false && strpos($html, 'donation-records') === false, 'Board does not render campaigns editor or records');
foreach (array('ajax_save_campaign', 'ajax_get_records', 'ajax_save_settings', 'ajax_delete_campaign') as $handler) {
    $t->check(denied(array($donations, $handler)), 'Board denied ' . $handler);
}
as_user('pta_donations_campaign');
$_POST = array('name' => 'Reading challenge');
$t->check(result(array($donations, 'ajax_save_campaign'))['id'] > 0, 'Campaign user can create a campaign');
foreach (array('ajax_get_records', 'ajax_save_settings', 'ajax_delete_campaign') as $handler) {
    $t->check(denied(array($donations, $handler)), 'Campaign user denied ' . $handler);
}
as_user('pta_donations_reconcile');
$t->check(isset(result(array($donations, 'ajax_get_records'))['records']), 'Reconciliation can load donation records');
$t->check(denied(array($donations, 'ajax_save_campaign')), 'Reconciliation cannot edit campaigns');

as_user('pta_classes_assigned');
WP_Shim::$post_meta[12]['_class_chaperone'] = '42';
WP_Shim::$post_meta[13]['_class_chaperone_email'] = 'ada@example.test';
WP_Shim::$post_meta[14]['_class_chaperone'] = '42';
WP_Shim::$post_meta[15]['_class_chaperone'] = '42';
WP_Shim::$post_meta[11]['_class_variable_pricing'] = 'yes';
WP_Shim::$post_meta[13]['_class_variable_pricing'] = 'yes';
$t->check(Azure_Classes_Module::can_view_class(wc_get_product(11)), 'Assigned class via author');
$t->check(Azure_Classes_Module::can_view_class(wc_get_product(12)), 'Assigned class via chaperone ID');
$_GET = array('tab' => 'classes', 'class_id' => 11);
$html = render_page('selling');
$t->check(strpos($html, 'Class-11') !== false && strpos($html, 'Class-12') !== false && strpos($html, 'Class-13') === false, 'Only associated class names rendered');
list($counts) = Azure_Classes_Module::enrollment_summary(wc_get_products(array()));
$t->equals(array(11 => 2), $counts, 'Class statistics exclude unassigned orders');
$_GET['class_id'] = 13;
$t->check(denied(function () { render_page('selling'); }), 'Unassigned class detail link denied');
foreach (array(13, 14, 15, 0, 999) as $id) {
    $_POST = array('product_id' => $id);
    $t->check(denied(array($classes, 'ajax_get_commitments')), 'Unassociated, non-class or missing product denied: ' . $id);
}
$_POST = array('product_id' => 11);
$rows = result(array($classes, 'ajax_get_commitments'))['orders'];
$t->equals(array(array('quantity' => 2, 'customer' => 'Ada', 'email' => 'ada@example.test')), $rows, 'Only the assigned class contact; no orders or mixed items');
as_user('pta_classes_reconcile');
$rows = result(array($classes, 'ajax_get_commitments'))['orders'];
$t->equals(array(array('quantity' => 2, 'order_id' => 579, 'status' => 'completed', 'amount' => '23.00 USD')), $rows, 'Class reconciliation sees line amount only, no contact or other items');
$t->check(denied(array($classes, 'ajax_set_final_price')) && denied(array($classes, 'ajax_send_payment_requests')), 'Reconciliation cannot change prices or bill families');

foreach (array('pta_reports_totals', 'pta_order_review') as $cap) {
    as_user($cap);
    $_GET = array('tab' => 'reports');
    $html = render_page('selling');
    $t->equals($cap === 'pta_order_review', strpos($html, 'invoice-579') !== false, 'Order numbers limited to review: ' . $cap);
    $t->equals($cap === 'pta_reports_totals', strpos($html, '89.00') !== false, 'Aggregate net limited to totals: ' . $cap);
    $t->check(strpos($html, 'ada@example.test') === false, 'No contact fields: ' . $cap);
    $_GET['subtab'] = 'saved';
    $t->check(denied(function () { render_page('orders-reports'); }), 'No saved reports: ' . $cap);
    foreach (array('ajax_preview', 'ajax_save', 'ajax_search_products', 'handle_export', 'handle_export_saved') as $handler) {
        $t->check(denied(array($reports, $handler)), $cap . ' denied ' . $handler);
    }
}
as_user('pta_reports_orders');
$t->equals(array('new', 'saved'), array_keys(Azure_Orders_Reports_Module::allowed_views()), 'Order details and exports can use the builder');
foreach (array('ajax_save', 'ajax_delete', 'ajax_duplicate') as $handler) {
    $t->check(denied(array($reports, $handler)), 'Order reports cannot change shared reports: ' . $handler);
}
$_GET = array('duplicate' => 1);
$t->check(denied(function () { render_page('orders-reports'); }), 'Direct report duplication also denied');
exit($t->finish());
