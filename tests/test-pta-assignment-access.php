<?php
require_once __DIR__.'/wp-shim.php';
require_once dirname(__DIR__).'/Azure Plugin/includes/class-pta-access.php';

class WooCommerce {}
class Azure_Membership_Module {}
class AccessRoster {
    public $prefix = 'wp_';
    public $roles = [];
    public $depts = [];
    public $assignments = [];
    public $queries = 0;
    public function department($id,$name) {
        $this->depts[$id] = (object) ['id'=>$id,'name'=>$name,'created_at'=>'2026-01-01'];
    }
    public function role($id,$name,$dept,$vp=null) {
        $this->roles[$id] = (object) ['id'=>$id,'name'=>$name,'department_id'=>$dept,'vp_for_department_id'=>$vp,'created_at'=>'2026-01-01'];
    }
    public function get_results($query) {
        return strpos($query,'pta_departments') !== false ? $this->depts : $this->roles;
    }
    public function prepare($sql,$user_id) {
        if (strpos($sql,"status = 'active'") === false || strpos($sql,'is_primary') !== false) {
            throw new Exception('Check all active duties, not just a primary duty');
        }
        return $user_id;
    }
    public function get_col($id) {
        ++$this->queries;
        return $this->assignments[$id] ?? [];
    }
}

function duty($id,$cap,$base=[]) {
    $resolved = Azure_PTA_Access::filter_caps($base,[$cap],[],(object)['ID'=>$id]);
    return !empty($resolved[$cap]);
}

$t = new TestRunner('PTA position and department access');
$wpdb = new AccessRoster();
foreach (Azure_PTA_Access::MODULES as $name) {
    WP_Shim::$settings['enable_'.$name] = true;
}
$wpdb->department(23,'Board of Directors');
$wpdb->department(12,'Communications');
$wpdb->department(93,'Ways and Means');
$wpdb->department(9,'Events');
$wpdb->department(35,'Enrichment - Before and After School');
$wpdb->role(1,'Newsletter',12);
$wpdb->role(2,'VP Communications and Technology',23,12);
$wpdb->role(3,'Treasurer',93);
$wpdb->role(4,'Treasurer',23);
$wpdb->role(5,'Calendar Coordinator',12);
$wpdb->role(6,'VP Community Events',23,9);
$wpdb->role(7,'School Dance',9);
$wpdb->role(8,'VP Enrichment - Before and After School',23,35);
$wpdb->role(9,'Newsletter',9);
$wpdb->role(10,'Secretary',23);
Azure_PTA_Access::install();
$wpdb->assignments = [1=>[1,7],2=>[2],3=>[3],4=>[4],5=>[5],6=>[6],7=>[7],8=>[8],9=>[9],10=>[10]];
$t->check(duty(1,'pta_newsletter_send') && duty(1,'pta_create_calendar_series'), 'multiple positions combine duties');
$t->equals(1,$wpdb->queries,'request cache avoids repeated assignment lookups');
$t->check(duty(2,'pta_newsletter_audience') && duty(2,'pta_directory_view') && duty(2,'pta_notifications_draft'), 'VP has officer, department and lead tasks');
$t->check(!duty(3,'pta_reports_orders') && duty(3,'pta_reports_totals'), 'same title outside board does not grant detailed reports');
$t->check(duty(4,'pta_reports_orders') && duty(4,'pta_membership_review'), 'officer Treasurer may reconcile');
$t->check(duty(5,'pta_manage_calendar_series') && duty(6,'pta_manage_calendar_series'), 'live coordinator and community VP names');
$t->check(duty(7,'pta_create_calendar_series') && !duty(7,'pta_manage_calendar_series'), 'events member creates but cannot manage all');
$t->check(duty(8,'pta_classes_assigned') && duty(8,'pta_create_calendar_series'), 'before and after school tasks');
$t->check(!duty(9,'pta_newsletter_send'), 'same title in wrong department does not grant sending');
$t->check(!duty(10,'manage_pta_finance') && duty(10,'pta_page_membership',['manage_pta_finance'=>true]), 'independent finance grant not copied to Secretary');
$t->check(duty(20,'pta_workspace',['manage_woocommerce'=>true]) && duty(20,'pta_page_selling_reports',['manage_woocommerce'=>true]), 'independent shop manager works');
$t->check(!duty(20,'pta_workspace',['edit_posts'=>true]) && duty(20,'edit_pages',['edit_pages'=>true]), 'Editor alone has no PTA work');
$t->check(duty(20,'pta_workspace',['manage_options'=>true]), 'administrator access survives');
$t->check(!duty(1,'pta_newsletter_send',['pta_newsletter_send'=>false]), 'explicit restriction wins');
foreach (['manage_options','manage_woocommerce','promote_users','access_pta_tools','scan_tickets','edit_users'] as $cap) {
    $t->check(!duty(2,$cap),"no automatic $cap");
}
$wpdb->roles[1]->name = 'Renamed position';
Azure_PTA_Access::flush();
$t->check(duty(1,'pta_newsletter_send'),'renaming does not revoke an ID mapping');
$policy = Azure_PTA_Access::policy();
$policy['r7']['records']['pta_ticket_scan']['event'] = [37];
$policy['d9']['records']['pta_rsvp_assigned']['event'] = [38];
$policy['d9']['records']['pta_volunteer_assigned']['sheet'] = [52];
$policy['r1']['tasks'][] = 'pta_ticket_scan';
$policy['d12']['members'] = [1];
$policy['d12']['hidden'] = ['azure-plugin-newsletter'];
$policy['d12']['tasks'][] = 'pta_newsletter_send';
update_option(Azure_PTA_Access::OPTION,$policy);
Azure_PTA_Access::flush();
$t->equals(true,Azure_PTA_Access::menu_visibility(1,'pta_page_newsletter','azure-plugin-newsletter'),'another eligible source keeps the link');
$t->check(duty(1,'pta_ticket_scan') && !Azure_PTA_Access::event_scope(false,37,1,'pta_ticket_scan'),'unrelated role cannot supply a record for another role’s task');
$t->check(Azure_PTA_Access::event_scope(false,38,1,'pta_rsvp_assigned') && !Azure_PTA_Access::event_scope(false,39,1,'pta_rsvp_assigned'),'department covers only selected events');
$t->check(Azure_PTA_Access::sheet_scope(false,52,1) && !Azure_PTA_Access::sheet_scope(false,38,1),'volunteer sheet scope independent of event ID');
$wpdb->assignments[1] = [7];
Azure_PTA_Access::flush();
$t->check(!duty(1,'pta_newsletter_send') && duty(1,'pta_newsletter_draft'), 'position removal revokes sending while direct department keeps drafts');
$t->equals(false,Azure_PTA_Access::menu_visibility(1,'pta_page_newsletter','azure-plugin-newsletter'),'hiding the only eligible source does not revoke the task');
$policy['d12']['members'] = [];
update_option(Azure_PTA_Access::OPTION,$policy);
Azure_PTA_Access::flush();
$t->check(!duty(1,'pta_newsletter_draft') && duty(1,'pta_create_calendar_series'),'ending one department leaves other duties');
$wpdb->assignments[1] = [];
Azure_PTA_Access::flush();
$t->check(!duty(1,'pta_workspace'),'no remaining duties removes PTA workspace');
$t->check(!Azure_PTA_Access::sheet_scope(false,52,1) && !Azure_PTA_Access::event_scope(false,38,1,'pta_rsvp_assigned'),'removal ends inherited record access');
$wpdb->roles[4]->created_at = '2026-02-01';
Azure_PTA_Access::flush();
$t->check(!duty(4,'pta_reports_orders'),'a reused role ID cannot inherit the previous position grant');
WP_Shim::$settings['enable_calendar'] = false;
$t->check(!duty(7,'pta_page_calendar') && !duty(7,'pta_create_calendar_series'),'disabled module suppressed');
WP_Shim::$settings['enable_pta'] = false;
$t->check(!duty(2,'pta_newsletter_send'),'disabled roster stops derived permissions');
exit($t->finish() ? 1 : 0);
