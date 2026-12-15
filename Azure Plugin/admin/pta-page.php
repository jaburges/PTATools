<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/includes/class-pta-roster-access.php';

$can_manage_roster = Azure_PTA_Roster_Access::can_manage();
if (!$can_manage_roster && !current_user_can('pta_directory_view') && !current_user_can('pta_assignment_propose')) {
    wp_die('You do not have access to the PTA directory.', '', array('response' => 403));
}

// Keep officer requests out of the management data queries and inline scripts.
if (!$can_manage_roster) {
    include __DIR__ . '/pta-directory.php';
    return;
}

// Get PTA statistics
$pta_manager = null;
$departments = array();
if (class_exists('Azure_PTA_Manager')) {
    try {
        $pta_manager = Azure_PTA_Manager::get_instance();
        $departments = $pta_manager->get_departments(true);
    } catch (Exception $e) {
        Azure_Logger::error('PTA Page: Failed to initialize PTA Manager - ' . $e->getMessage());
    }
}
$total_roles = 0;
$filled_roles = 0;
$total_assignments = 0;

foreach ($departments as $dept) {
    $total_roles += count($dept->roles);
    foreach ($dept->roles as $role) {
        if ($role->assigned_count >= $role->max_occupants) {
            $filled_roles++;
        }
        $total_assignments += $role->assigned_count;
    }
}

// Get sync queue status
global $wpdb;
$sync_table = null;
$sync_stats = array();
$unassigned_users = array();

if (class_exists('Azure_PTA_Database')) {
    try {
        $sync_table = Azure_PTA_Database::get_table_name('sync_queue');
        if ($sync_table) {
            $sync_stats['pending'] = $wpdb->get_var("SELECT COUNT(*) FROM $sync_table WHERE status = 'pending'");
            $sync_stats['failed'] = $wpdb->get_var("SELECT COUNT(*) FROM $sync_table WHERE status = 'failed'");
            $sync_stats['completed_today'] = $wpdb->get_var("SELECT COUNT(*) FROM $sync_table WHERE status = 'completed' AND DATE(processed_at) = CURDATE()");
        }

        // Get users with no role assignments
        $assignments_table = Azure_PTA_Database::get_table_name('assignments');
        if ($assignments_table) {
            $unassigned_users = $wpdb->get_results("
                SELECT u.ID, u.display_name, u.user_email, u.user_registered
                FROM {$wpdb->users} u
                LEFT JOIN $assignments_table ra ON u.ID = ra.user_id AND ra.status = 'active'
                WHERE ra.user_id IS NULL
                AND u.ID NOT IN (SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = 'wp_capabilities' AND meta_value LIKE '%administrator%')
                ORDER BY u.user_registered DESC
                LIMIT 10
            ");
        }
    } catch (Exception $e) {
        Azure_Logger::error('PTA Page: Failed to get sync stats - ' . $e->getMessage());
    }
}
?>

<div class="wrap">
    <h1>PTA Tools - PTA Roles & Organization</h1>
    <?php include __DIR__ . '/pta-duty-proposals.php'; ?>
    
    <!-- Module Toggle Section -->
    <div class="module-status-section">
        <h2>Module Status</h2>
        <div class="module-card module-toggle-card <?php echo Azure_Settings::is_module_enabled('pta') ? 'enabled' : 'disabled'; ?>">
            <div class="module-info">
                <h3><span class="dashicons dashicons-networking"></span> PTA Roles Manager Module</h3>
                <p>Manage PTA organizational structure with Azure AD sync</p>
            </div>
            <div class="module-control">
                <label class="switch">
                    <input type="checkbox" class="module-toggle" data-module="pta" <?php checked(Azure_Settings::is_module_enabled('pta')); ?> />
                    <span class="slider"></span>
                </label>
                <span class="toggle-status"><?php echo Azure_Settings::is_module_enabled('pta') ? 'Enabled' : 'Disabled'; ?></span>
            </div>
        </div>
        <div class="notice notice-warning inline pta-disabled-notice" <?php echo Azure_Settings::is_module_enabled('pta') ? 'style="display:none;"' : ''; ?>>
            <p><strong>PTA module is disabled.</strong> Enable it above or in the <a href="<?php echo admin_url('admin.php?page=azure-plugin'); ?>">main settings</a> to use PTA functionality.</p>
        </div>
    </div>
    
    <div class="azure-pta-dashboard">
        <!-- PTA Statistics -->
        <div class="pta-stats-section">
            <h2>Organization Overview</h2>
            
            <div class="stats-cards">
                <div class="stat-card">
                    <div class="stat-number"><?php echo count($departments); ?></div>
                    <div class="stat-label">Departments</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_roles; ?></div>
                    <div class="stat-label">Total Roles</div>
                </div>
                
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $filled_roles; ?></div>
                    <div class="stat-label">Filled Roles</div>
                </div>
                
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_assignments; ?></div>
                    <div class="stat-label">Active Assignments</div>
                </div>
            </div>
            
            <?php if (!empty($sync_stats)): ?>
            <h3 style="margin-top: 25px;">Sync Status</h3>
            <div class="stats-cards">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo intval($sync_stats['pending']); ?></div>
                    <div class="stat-label">Pending</div>
                </div>
                <div class="stat-card error">
                    <div class="stat-number"><?php echo intval($sync_stats['failed']); ?></div>
                    <div class="stat-label">Failed</div>
                </div>
                <div class="stat-card success">
                    <div class="stat-number"><?php echo intval($sync_stats['completed_today']); ?></div>
                    <div class="stat-label">Completed Today</div>
                </div>
            </div>
            <?php endif; ?>
        </div>
        
        <!-- Quick Actions -->
        <div class="pta-actions-section">
            <h2>Quick Actions</h2>
            
            <div class="action-buttons">
                <button type="button" class="button button-primary" id="show-org-chart">
                    <span class="dashicons dashicons-networking"></span>
                    View Org Chart
                </button>
                
                <button type="button" class="button" id="manage-people">
                    <span class="dashicons dashicons-admin-users"></span>
                    Manage People
                </button>
                
                <button type="button" class="button" id="manage-roles">
                    <span class="dashicons dashicons-businessperson"></span>
                    Manage Roles
                </button>
                
                <button type="button" class="button" id="manage-departments">
                    <span class="dashicons dashicons-building"></span>
                    Manage Departments
                </button>
                
                <a href="<?php echo admin_url('admin.php?page=azure-plugin-pta-groups'); ?>" class="button">
                    <span class="dashicons dashicons-admin-network"></span>
                    Manage O365 Groups
                </a>

                <a href="<?php echo admin_url('admin.php?page=azure-plugin-pta-role-editor'); ?>" class="button">
                    <span class="dashicons dashicons-admin-users"></span>
                    Role Editor
                </a>
                <a href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-access')); ?>" class="button">
                    Automatic access &amp; department members
                </a>

                <button type="button" class="button test-pta-sync">
                    <span class="dashicons dashicons-update"></span>
                    Test Sync Connection
                </button>
                
            </div>
        </div>
        
        <!-- Unassigned Users Alert -->
        <?php if (!empty($unassigned_users)): ?>
        <div class="unassigned-users-section">
            <h2>⚠️ Users Without Role Assignments</h2>
            <p>The following users have no role assignments. Consider assigning roles or removing their accounts.</p>
            
            <div class="unassigned-users-list">
                <?php foreach ($unassigned_users as $user): ?>
                <div class="unassigned-user">
                    <div class="user-info">
                        <strong><?php echo esc_html($user->display_name); ?></strong>
                        <span class="user-email"><?php echo esc_html($user->user_email); ?></span>
                        <span class="user-registered">Registered: <?php echo date('M j, Y', strtotime($user->user_registered)); ?></span>
                    </div>
                    <div class="user-actions">
                        <button type="button" class="button button-small assign-role-btn" data-user-id="<?php echo $user->ID; ?>">
                            Assign Role
                        </button>
                        <button type="button" class="button button-small delete-user-btn" data-user-id="<?php echo $user->ID; ?>" data-user-name="<?php echo esc_attr($user->display_name); ?>">
                            Delete User
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- React App Container -->
        <div id="pta-react-app" style="display: none;">
            <div class="pta-app-loading">
                <div class="loading-spinner"></div>
                <p>Loading PTA Management Interface...</p>
            </div>
        </div>
        
        <!-- Department Quick Overview -->
        <div class="departments-overview-section">
            <h2>Departments Overview</h2>
            
            <div class="departments-grid">
                <?php foreach ($departments as $dept): ?>
                <div class="department-card">
                    <div class="dept-header">
                        <h3><?php echo esc_html($dept->name); ?></h3>
                        <?php if ($dept->vp_info): ?>
                        <div class="dept-vp">
                            VP: <strong><?php echo esc_html($dept->vp_info['display_name']); ?></strong>
                        </div>
                        <?php else: ?>
                        <div class="dept-vp no-vp">No VP Assigned</div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="dept-stats">
                        <div class="dept-stat">
                            <span class="stat-number"><?php echo count($dept->roles); ?></span>
                            <span class="stat-label">Roles</span>
                        </div>
                        <div class="dept-stat">
                            <?php 
                            $dept_assignments = 0;
                            $dept_filled = 0;
                            foreach ($dept->roles as $role) {
                                $dept_assignments += $role->assigned_count;
                                if ($role->assigned_count >= $role->max_occupants) {
                                    $dept_filled++;
                                }
                            }
                            ?>
                            <span class="stat-number"><?php echo $dept_assignments; ?></span>
                            <span class="stat-label">Assignments</span>
                        </div>
                        <div class="dept-stat">
                            <span class="stat-number"><?php echo $dept_filled; ?></span>
                            <span class="stat-label">Filled</span>
                        </div>
                    </div>
                    
                    <div class="dept-roles">
                        <h4>Recent Roles:</h4>
                        <div class="roles-list">
                            <?php 
                            $role_count = 0;
                            foreach ($dept->roles as $role): 
                                if ($role_count >= 5) break;
                                $status_class = '';
                                if ($role->assigned_count >= $role->max_occupants) {
                                    $status_class = 'filled';
                                } elseif ($role->assigned_count > 0) {
                                    $status_class = 'partial';
                                } else {
                                    $status_class = 'open';
                                }
                                $role_count++;
                            ?>
                            <div class="role-item <?php echo $status_class; ?>">
                                <span class="role-name"><?php echo esc_html($role->name); ?></span>
                                <span class="role-status"><?php echo $role->assigned_count; ?>/<?php echo $role->max_occupants; ?></span>
                            </div>
                            <?php endforeach; ?>
                            
                            <?php if (count($dept->roles) > 5): ?>
                            <div class="more-roles">
                                +<?php echo count($dept->roles) - 5; ?> more roles
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <div class="dept-actions">
                        <button type="button" class="button button-small view-dept-details" data-dept-id="<?php echo $dept->id; ?>">
                            View Details
                        </button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        
        <!-- Sync Queue Status -->
        <?php if (!empty($sync_stats) && ($sync_stats['pending'] > 0 || $sync_stats['failed'] > 0)): ?>
        <div class="sync-queue-section">
            <h2>Sync Queue Status</h2>
            <p class="description">The sync queue contains jobs to sync PTA role changes to Azure AD. These are processed automatically every 5 minutes.</p>
            
            <?php if ($sync_stats['failed'] > 0): ?>
            <div class="notice notice-error inline" style="margin: 10px 0;">
                <p><strong><?php echo $sync_stats['failed']; ?> sync jobs have failed.</strong></p>
            </div>
            <?php endif; ?>
            
            <?php if ($sync_stats['pending'] > 0): ?>
            <div class="notice notice-warning inline" style="margin: 10px 0;">
                <p><strong><?php echo $sync_stats['pending']; ?> sync jobs are pending.</strong></p>
            </div>
            <?php endif; ?>
            
            <div class="sync-queue-actions" style="margin-top: 15px; display: flex; gap: 10px; flex-wrap: wrap;">
                <button type="button" class="button button-primary process-sync-queue">
                    <span class="dashicons dashicons-update"></span>
                    Process Queue Now
                </button>
                <button type="button" class="button clear-pending-queue" data-type="pending">
                    <span class="dashicons dashicons-dismiss"></span>
                    Clear Pending (<?php echo intval($sync_stats['pending']); ?>)
                </button>
                <?php if ($sync_stats['failed'] > 0): ?>
                <button type="button" class="button clear-failed-queue" data-type="failed">
                    <span class="dashicons dashicons-trash"></span>
                    Clear Failed (<?php echo intval($sync_stats['failed']); ?>)
                </button>
                <?php endif; ?>
            </div>
            
            <p class="description" style="margin-top: 10px; font-size: 12px; color: #666;">
                <strong>Note:</strong> Pending sync jobs are for syncing WordPress role changes TO Azure AD (e.g., updating job titles). 
                If you're not using Azure AD write-back, you can safely clear these pending items.
            </p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modals -->
<div id="role-assignment-modal" class="modal" style="display: none;">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Assign Role to User</h2>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <form id="role-assignment-form">
                <input type="hidden" id="assignment-user-id" name="user_id">
                
                <div class="form-field">
                    <label for="assignment-role-id">Select Role:</label>
                    <select id="assignment-role-id" name="role_id" required>
                        <option value="">-- Select a Role --</option>
                        <?php foreach ($departments as $dept): ?>
                            <optgroup label="<?php echo esc_attr($dept->name); ?>">
                                <?php foreach ($dept->roles as $role): ?>
                                    <?php if ($role->open_positions > 0): ?>
                                    <option value="<?php echo $role->id; ?>">
                                        <?php echo esc_html($role->name); ?> (<?php echo $role->open_positions; ?> open)
                                    </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-field">
                    <label>
                        <input type="checkbox" id="assignment-is-primary" name="is_primary">
                        Make this the user's primary role
                    </label>
                    <p class="description">Primary roles determine the user's department and manager hierarchy.</p>
                </div>
                
                <div class="form-actions">
                    <button type="submit" class="button button-primary">Assign Role</button>
                    <button type="button" class="button modal-cancel">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Unassign Role Modal -->
<div id="unassign-role-modal" class="modal" style="display: none;">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Unassign Roles from User</h2>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <p id="unassign-user-info" style="margin-bottom: 15px;"></p>
            <form id="unassign-role-form">
                <input type="hidden" id="unassign-user-id" name="user_id">
                
                <div class="form-field">
                    <label><strong>Select roles to unassign:</strong></label>
                    <div id="unassign-roles-list" style="margin-top: 10px; max-height: 300px; overflow-y: auto;">
                        <!-- Roles will be loaded dynamically -->
                        <p class="loading">Loading roles...</p>
                    </div>
                    <div style="margin-top: 10px; border-top: 1px solid #ddd; padding-top: 10px;">
                        <label>
                            <input type="checkbox" id="unassign-select-all"> 
                            <strong>Select All</strong>
                        </label>
                    </div>
                </div>
                
                <div class="form-actions" style="margin-top: 20px;">
                    <button type="submit" class="button button-primary button-link-delete">Unassign Selected Roles</button>
                    <button type="button" class="button modal-cancel">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- People Management Modal -->
<div id="people-modal" class="modal" style="display: none;">
    <div class="modal-content modal-wide">
        <div class="modal-header">
            <h2>Manage People & Role Assignments</h2>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="people-management-container">
                <div class="people-search">
                    <input type="text" id="people-search" placeholder="Search people..." class="regular-text">
                    <button type="button" class="button refresh-users">Refresh</button>
                </div>
                
                <div id="people-users-list" class="users-grid">
                    <!-- Users will be loaded here -->
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Roles Management Modal -->
<div id="roles-modal" class="modal" style="display: none;">
    <div class="modal-content modal-wide">
        <div class="modal-header">
            <h2>Manage Roles & Assignments</h2>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="roles-management-container">
                <div class="roles-filter">
                    <select id="department-filter">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                        <option value="<?php echo $dept->id; ?>"><?php echo esc_html($dept->name); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <select id="status-filter">
                        <option value="">All Statuses</option>
                        <option value="open">Open Positions</option>
                        <option value="filled">Completely Filled</option>
                        <option value="partial">Partially Filled</option>
                    </select>
                    <button type="button" class="button refresh-roles">Refresh</button>
                </div>
                
                <div id="roles-list" class="roles-grid">
                    <!-- Roles will be loaded here -->
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Departments Management Modal -->
<div id="departments-modal" class="modal" style="display: none;">
    <div class="modal-content modal-wide">
        <div class="modal-header">
            <h2>Manage Departments & VPs</h2>
            <button type="button" class="modal-close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="departments-management-container">
                <div class="departments-actions" style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 10px;">
                    <button type="button" class="button refresh-departments">Refresh</button>
                    <button type="button" class="button button-primary auto-assign-vps">Auto-Assign VPs</button>
                    <button type="button" class="button" id="auto-assign-all-vps">Auto-Assign All VPs</button>
                    <button type="button" class="button button-primary" id="add-department-btn">Add New Department</button>
                </div>
                
                <div id="departments-list" class="departments-grid" style="width: 100%; margin-top: 15px;">
                    <!-- Departments will be loaded here -->
                </div>
            </div>
        </div>
    </div>
</div>

<!-- PTA Shortcodes Reference -->
<div class="pta-shortcodes-section">
    <h2>Available PTA Shortcodes</h2>
    <p>Use these shortcodes to display PTA roles and organizational information on any page or post.</p>
    
    <div class="shortcode-examples">
        <div class="shortcode-example">
            <h4>Roles Directory</h4>
            <code>[pta-roles-directory department="communications" show_image="true" columns="3" layout="grid"]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>department:</strong> "communications", "events", "volunteers", etc. (default: all)</li>
                <li><strong>description:</strong> true/false - Show role descriptions (default: false)</li>
                <li><strong>status:</strong> "all", "open", "filled", "partial" - Filter by status (default: all)</li>
                <li><strong>columns:</strong> 1-5 - Number of columns for grid layout (default: 3)</li>
                <li><strong>width:</strong> Max width of the block, centered - e.g. "1100px" or "80%" (default: fills the container)</li>
                <li><strong>show_count:</strong> true/false - Show position counts (default: true)</li>
                <li><strong>layout:</strong> "grid", "list", "cards", "team-cards" - Layout style (default: grid)</li>
                <li><strong>show_image:</strong> true/false - Show each person's photo when they have one (default: false). Roles never have a photo.</li>
                <li><strong>photo_size:</strong> Number - Photo size in pixels (default: 80)</li>
                <li><strong>show_contact:</strong> true/false - Show email links (default: true)</li>
                <li><strong>show-PTSA-memberships:</strong> true/false - Show the PTSA Member pill beside each person (default: true)</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Leadership Structure Layout</h4>
            <code>[pta-roles-directory leadership_structure="true" leader_role="president" show_image="true" columns="4"]</code>
            <p>Displays the leader role centered above all other roles in a hierarchical layout.</p>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>leadership_structure:</strong> true/false - Enable hierarchy layout (default: false)</li>
                <li><strong>leader_role:</strong> Role slug/name to show as leader (default: "president")</li>
                <li><strong>leader_photo_size:</strong> Leader photo size in pixels (default: 120)</li>
                <li>Plus all standard Roles Directory parameters</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Department Roles</h4>
            <code>[pta-department-roles department="communications" show_vp=true show_description=false]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>department:</strong> Required - Department slug or name</li>
                <li><strong>show_vp:</strong> true/false - Show department VP (default: true)</li>
                <li><strong>show_description:</strong> true/false - Show role descriptions (default: false)</li>
                <li><strong>layout:</strong> "list", "cards" - Layout style (default: list)</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Organization Chart</h4>
            <code>[pta-org-chart department="all" interactive=true height="500px"]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>department:</strong> "all" or specific department - Scope of chart (default: all)</li>
                <li><strong>interactive:</strong> true/false - Enable click interactions (default: false)</li>
                <li><strong>height:</strong> CSS height value - Chart height (default: 400px)</li>
                <li><strong>width:</strong> Max width of the chart, centered - e.g. "1600px" (default: fills the container). Allow roughly 200px per department.</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Role Card</h4>
            <code>[pta-role-card role="president" show_image="true" photo_size="100" show_contact="true" show_assignments="false"]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>role:</strong> Required - Role slug or name</li>
                <li><strong>show_contact:</strong> true/false - Show contact information (default: false)</li>
                <li><strong>show_description:</strong> true/false - Show role description (default: true)</li>
                <li><strong>show_assignments:</strong> true/false - Show current assignments (default: true)</li>
                <li><strong>show_image:</strong> true/false - Show each assigned person's photo when they have one (default: false)</li>
                <li><strong>photo_size:</strong> Number - Photo size in pixels (default: 80)</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Department VP</h4>
            <code>[pta-department-vp department="communications" show_email=true]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>department:</strong> Required - Department slug or name</li>
                <li><strong>show_contact:</strong> true/false - Show contact info (default: false)</li>
                <li><strong>show_email:</strong> true/false - Show email address (default: false)</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Open Positions</h4>
            <code>[pta-open-positions department="all" limit=10 show_description=true]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>department:</strong> "all" or specific department (default: all)</li>
                <li><strong>limit:</strong> Number of positions to show - use -1 for all (default: -1)</li>
                <li><strong>show_department:</strong> true/false - Show department name (default: true)</li>
                <li><strong>show_description:</strong> true/false - Show role descriptions (default: false)</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>Role Description</h4>
            <code>[Role-description role="president"]</code>
            <p>Full write-up for a role: description, key responsibilities, time commitment, main point of contact, and pro tip. Omit <code>role</code> to list every role that has copy.</p>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>role</strong> or <strong>slug:</strong> Role name or slug (optional — omit to list all)</li>
                <li><strong>department:</strong> Limit a listing to one department</li>
                <li><strong>show_description / show_responsibilities / show_time / show_point_of_contact / show_protip:</strong> true/false (all default true)</li>
                <li><strong>show_filter:</strong> true/false — search, department chips, and jump list when listing more than one role (default: true)</li>
            </ul>
        </div>
        
        <div class="shortcode-example">
            <h4>User Roles</h4>
            <code>[pta-user-roles user_id=123 show_department=true]</code>
            <p><strong>Parameters:</strong></p>
            <ul>
                <li><strong>user_id:</strong> WordPress user ID - defaults to current user if logged in</li>
                <li><strong>show_department:</strong> true/false - Show department names (default: true)</li>
                <li><strong>show_description:</strong> true/false - Show role descriptions (default: false)</li>
            </ul>
        </div>
    </div>
    
</div>

<?php
/* Role choices for the VP picker's filter, built from the roles that users
 * actually hold so empty roles are not offered. count_users() is one query and
 * gives the counts, which matter here: they are what makes it obvious at a
 * glance that "Azure AD User" is the short, useful list and "All users" is not. */
$pta_role_counts = count_users();
$pta_avail_roles = isset($pta_role_counts['avail_roles']) ? $pta_role_counts['avail_roles'] : array();

$pta_role_choices = array(
    array(
        'slug'  => 'all',
        'name'  => __('All users', 'azure-plugin'),
        'count' => isset($pta_role_counts['total_users']) ? (int) $pta_role_counts['total_users'] : 0,
    ),
);

foreach (wp_roles()->get_names() as $pta_role_slug => $pta_role_name) {
    $pta_role_count = isset($pta_avail_roles[$pta_role_slug]) ? (int) $pta_avail_roles[$pta_role_slug] : 0;
    if ($pta_role_count < 1) {
        continue;
    }
    $pta_role_choices[] = array(
        'slug'  => $pta_role_slug,
        'name'  => translate_user_role($pta_role_name),
        'count' => $pta_role_count,
    );
}
?>
<script>
jQuery(document).ready(function($) {
    /* VPs are board members, who sign in through SSO, so the picker opens on
     * the Azure AD User role. Falls back to all users if nobody holds it, which
     * would otherwise present an empty picker with no obvious cause. */
    var ptaRoleChoices = <?php echo wp_json_encode($pta_role_choices); ?>;
    var ptaDefaultRoleFilter = ptaRoleChoices.some(function(r) { return r.slug === 'azuread'; })
        ? 'azuread'
        : 'all';

    /* Held outside loadUsersAndRoles so the five places that refresh the People
     * list after an edit keep the chosen filter instead of snapping back. */
    var ptaPeopleRoleFilter = ptaDefaultRoleFilter;

    /* Client-side esc_html()/esc_attr(). Display names come from the public
     * newsletter signup and registration forms, and WordPress stores them with
     * double quotes intact, so anything concatenated into markup goes through
     * these. Existing entities are left alone, as esc_html() does, because core
     * already stores "&" in display names as "&amp;". */
    function ptaEscHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#[0-9]+|#x[0-9a-fA-F]+);)/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
    var ptaEscAttr = ptaEscHtml;

    function ptaEscUrl(value) {
        var url = String(value === null || value === undefined ? '' : value).trim();
        return /^https?:\/\//i.test(url) ? ptaEscAttr(url) : '';
    }

    function openUserPhotoPicker(userId, displayName, onSaved) {
        if (typeof wp === 'undefined' || !wp.media) {
            alert('The media library is not available. Refresh this page and try again.');
            return;
        }
        var frame = wp.media({
            title: 'Photo for ' + displayName,
            button: { text: 'Use this photo' },
            library: { type: 'image' },
            multiple: false
        });
        frame.on('select', function() {
            var att = frame.state().get('selection').first().toJSON();
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_set_user_photo',
                user_id: userId,
                attachment_id: att.id,
                nonce: azure_plugin_ajax.nonce
            }).done(function(res) {
                if (!res || !res.success) {
                    alert('Could not save photo: ' + ((res && res.data) || 'unknown error'));
                    return;
                }
                if (typeof onSaved === 'function') {
                    onSaved(res.data && res.data.url ? res.data.url : '');
                }
            }).fail(function() {
                alert('Network error saving photo');
            });
        });
        frame.open();
    }

    function removeUserPhoto(userId, onSaved) {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_remove_user_photo',
            user_id: userId,
            nonce: azure_plugin_ajax.nonce
        }).done(function(res) {
            if (!res || !res.success) {
                alert('Could not remove photo: ' + ((res && res.data) || 'unknown error'));
                return;
            }
            if (typeof onSaved === 'function') {
                onSaved('');
            }
        }).fail(function() {
            alert('Network error removing photo');
        });
    }

    /* One builder for every role filter, so the options and counts cannot
     * diverge between the People list and the VP pickers. */
    function buildRoleFilterSelect(className, selectedSlug) {
        var $filter = $('<select>', { 'class': className });

        ptaRoleChoices.forEach(function(role) {
            $filter.append($('<option>', {
                value: role.slug,
                text: role.name + ' (' + role.count + ')',
                selected: role.slug === selectedSlug
            }));
        });

        return $filter;
    }

    function roleFilterLabel(slug) {
        var match = ptaRoleChoices.filter(function(r) { return r.slug === slug; })[0];
        return match ? match.name : slug;
    }

    // Handle org chart view
    $('#show-org-chart').click(function() {
        loadPTAApp('org-chart');
    });
    
    // Handle management sections
    $('#manage-people').click(function() {
        showPeopleModal();
    });
    
    $('#manage-roles').click(function() {
        showRolesModal();
    });
    
    $('#manage-departments').click(function() {
        showDepartmentsModal();
    });
    
    // Initialize event handlers for elements that exist on page load
    bindDepartmentsActions();
    bindRolesActions();
    
    // Test sync connection
    $('.test-pta-sync').click(function() {
        var button = $(this);
        button.prop('disabled', true).html('<span class="spinner is-active"></span> Testing...');
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_test_sync',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            button.prop('disabled', false).html('<span class="dashicons dashicons-update"></span> Test Sync Connection');
            
            if (response.success) {
                alert('✅ Sync connection successful!\n\n' + response.data.message);
            } else {
                alert('❌ Sync connection failed: ' + (response.data || 'Unknown error'));
            }
        }).fail(function() {
            button.prop('disabled', false).html('<span class="dashicons dashicons-update"></span> Test Sync Connection');
            alert('❌ Network error occurred');
        });
    });

    // Reimport Default Tables functionality
    $('.reimport-default-tables').click(function() {
        var button = $(this);
        var originalHtml = button.html();
        
        if (!confirm('Import missing default departments and roles from CSV? Existing assignments will be preserved.')) {
            return;
        }
        
        button.prop('disabled', true).html('<span class="spinner is-active"></span> Reimporting...');
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_reimport_default_tables',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            button.prop('disabled', false).html(originalHtml);
            
            if (response.success) {
                alert('✅ Default tables reimported successfully!\n\n' + response.data.message);
                // Refresh the page to show updated data
                window.location.reload();
            } else {
                alert('❌ Reimport failed:\n\n' + response.data);
            }
        }).fail(function(xhr) {
            button.prop('disabled', false).html(originalHtml);
            alert('❌ Reimport failed:\n\n' + (xhr.responseJSON ? xhr.responseJSON.data : 'Unknown error'));
        });
    });
    
    // Import Roles from Azure AD (One-time pull)
    $('.import-roles-from-azure').click(function() {
        var button = $(this);
        var originalHtml = button.html();
        
        if (!confirm('Import Azure AD job titles for review in Manage People? No roles will be assigned.')) {
            return;
        }
        
        button.prop('disabled', true).html('<span class="spinner is-active"></span> Importing from Azure...');
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_import_roles_from_azure',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            button.prop('disabled', false).html(originalHtml);
            
            if (response.success) {
                var message = '✅ Import from Azure AD complete!\n\n' + response.data.message;
                
                if (response.data.errors && response.data.errors.length > 0) {
                    message += '\n\n⚠️ First few warnings:\n' + response.data.errors.join('\n');
                }
                
                alert(message);
                // Refresh the page to show updated assignments
                window.location.reload();
            } else {
                alert('❌ Import failed:\n\n' + response.data);
            }
        }).fail(function(xhr) {
            button.prop('disabled', false).html(originalHtml);
            alert('❌ Import failed:\n\n' + (xhr.responseJSON ? xhr.responseJSON.data : 'Unknown error'));
        });
    });
    
    // Process Sync Queue
    $('.process-sync-queue').click(function() {
        var button = $(this);
        var originalHtml = button.html();
        
        if (!confirm('This will process pending sync queue items.\n\nNote: Since Azure AD write-back may not be configured, items will be marked as completed.\n\nContinue?')) {
            return;
        }
        
        button.prop('disabled', true).html('<span class="spinner is-active"></span> Processing...');
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_process_sync_queue',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            button.prop('disabled', false).html(originalHtml);
            
            if (response.success) {
                alert('✅ ' + response.data.message + '\n\nPending before: ' + response.data.pending_before + '\nPending after: ' + response.data.pending_after);
                window.location.reload();
            } else {
                alert('❌ Processing failed: ' + (response.data || 'Unknown error'));
            }
        }).fail(function(xhr) {
            button.prop('disabled', false).html(originalHtml);
            alert('❌ Processing failed:\n\n' + (xhr.responseJSON ? xhr.responseJSON.data : 'Unknown error'));
        });
    });
    
    // Clear Sync Queue (Pending or Failed)
    $('.clear-pending-queue, .clear-failed-queue').click(function() {
        var button = $(this);
        var originalHtml = button.html();
        var clearType = button.data('type');
        var typeLabel = clearType === 'pending' ? 'pending' : 'failed';
        
        if (!confirm('Are you sure you want to clear all ' + typeLabel + ' sync queue items?\n\nThis action cannot be undone.')) {
            return;
        }
        
        button.prop('disabled', true).html('<span class="spinner is-active"></span> Clearing...');
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_clear_sync_queue',
            clear_type: clearType,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            button.prop('disabled', false).html(originalHtml);
            
            if (response.success) {
                alert('✅ ' + response.data.message + '\n\nRemaining items: ' + response.data.remaining);
                window.location.reload();
            } else {
                alert('❌ Clear failed: ' + (response.data || 'Unknown error'));
            }
        }).fail(function(xhr) {
            button.prop('disabled', false).html(originalHtml);
            alert('❌ Clear failed:\n\n' + (xhr.responseJSON ? xhr.responseJSON.data : 'Unknown error'));
        });
    });
    
    // Event handlers for buttons in the static unassigned users section
    $('.unassigned-users-section .assign-role-btn').on('click', function() {
        var userId = $(this).data('user-id');
        $('#assignment-user-id').val(userId);
        $('#role-assignment-modal').show();
    });
    
    $('.unassigned-users-section .delete-user-btn').on('click', function() {
        var userId = $(this).data('user-id');
        var userName = $(this).data('user-name');
        
        if (!confirm('Are you sure you want to delete ' + userName + '?\n\nThis will:\n- Remove them from WordPress\n- Remove them from Azure AD\n- Revoke all access\n\nThis action cannot be undone.')) {
            return;
        }
        
        var button = $(this);
        var userDiv = button.closest('.unassigned-user');
        
        button.prop('disabled', true).text('Deleting...');
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_delete_user',
            user_id: userId,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('✅ User deleted successfully!');
                userDiv.fadeOut(function() {
                    userDiv.remove();
                });
            } else {
                alert('❌ Failed to delete user: ' + (response.data || 'Unknown error'));
                button.prop('disabled', false).text('Delete User');
            }
        }).fail(function(xhr, status, error) {
            alert('❌ Network error: ' + error);
            button.prop('disabled', false).text('Delete User');
            console.error('Delete user AJAX error:', xhr, status, error);
        });
    });
    
    // Note: Assign role, delete user, and edit user buttons are now handled 
    // by delegated event handlers in bindPeopleActions() for dynamically created elements
    
    // Handle role assignment form
    $('#role-assignment-form').submit(function(e) {
        e.preventDefault();
        
        var formData = $(this).serialize();
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_assign_role',
            nonce: azure_plugin_ajax.nonce,
            user_id: $('#assignment-user-id').val(),
            role_id: $('#assignment-role-id').val(),
            is_primary: $('#assignment-is-primary').is(':checked')
        }, function(response) {
            if (response.success) {
                alert('✅ Role assigned successfully!');
                $('#role-assignment-modal').css('z-index', '').hide();
                location.reload();
            } else {
                alert('❌ Failed to assign role: ' + (response.data || 'Unknown error'));
            }
        });
    });
    
    // Modal controls
    $('.modal-close, .modal-cancel').click(function() {
        var modal = $(this).closest('.modal');
        // Reset z-index when closing
        modal.css('z-index', '').hide();
    });
    
    // Handle refresh buttons in modals
    $('.refresh-users').click(function() {
        loadUsersAndRoles();
    });
    
    $('.refresh-roles').click(function() {
        loadRolesList();
    });
    
    $('.refresh-departments').click(function() {
        loadDepartmentsList();
    });
    
    $('.auto-assign-vps').click(function() {
        assignAllVPs();
    });
    
    // Load React PTA App
    function loadPTAApp(section) {
        $('#pta-react-app').show();
        
        // This would load the React application
        // For now, show a placeholder message
        $('#pta-react-app').html('<div class="pta-app-placeholder"><h3>' + section.charAt(0).toUpperCase() + section.slice(1) + ' Management</h3><p>React-based interface will be loaded here.</p><button class="button" onclick="$(\'#pta-react-app\').hide();">Close</button></div>');
    }
    
    // Show People Management Modal
    function showPeopleModal() {
        loadUsersAndRoles();
        $('#people-modal').show();
    }
    
    // Show Roles Management Modal  
    function showRolesModal() {
        loadRolesList();
        $('#roles-modal').show();
    }
    
    // Show Departments Management Modal
    function showDepartmentsModal() {
        loadDepartmentsList();
        $('#departments-modal').show();
    }
    
    // Load users and roles for assignment
    function loadUsersAndRoles(roleFilter) {
        if (typeof roleFilter === 'string' && roleFilter !== '') {
            ptaPeopleRoleFilter = roleFilter;
        }

        /* Filtered server-side rather than by hiding rows: unfiltered this is
         * 735 rows, and the point of the filter is to not build them. */
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_users',
            nonce: azure_plugin_ajax.nonce,
            wp_role: ptaPeopleRoleFilter
        }, function(response) {
            if (response.success) {
                var usersList = $('#people-users-list');
                usersList.empty();
                
                // Add header with actions and bulk controls
                // The heading names the active filter. It used to read "Azure AD
                // Synced Users" while listing all 735 accounts regardless.
                var header = $('<div class="modal-section-header">' +
                    '<h4>People Management — ' + roleFilterLabel(ptaPeopleRoleFilter) + '</h4>' +
                    '<div class="section-actions">' +
                        '<input type="text" id="people-search-input" placeholder="Search people..." class="search-input">' +
                        '<button type="button" class="button" id="select-all-users">Select All</button>' +
                        '<button type="button" class="button" id="clear-selection-users">Clear</button>' +
                    '</div>' +
                '</div>');

                header.find('.section-actions').prepend(
                    $('<label>').css({ 'margin-right': '8px', 'font-size': '12px' })
                        .text('Role: ')
                        .append(
                            buildRoleFilterSelect('pta-people-role-filter', ptaPeopleRoleFilter)
                                .on('change', function() {
                                    loadUsersAndRoles($(this).val());
                                })
                        )
                );

                usersList.append(header);
                
                // Add bulk actions bar
                var bulkBar = $('<div class="bulk-actions-bar" style="margin: 10px 0; padding: 10px; background: #f9f9f9; border-left: 4px solid #0073aa; display: none;">' +
                    '<strong>Bulk Actions:</strong> ' +
                    '<select id="bulk-action-select">' +
                        '<option value="">-- Choose Action --</option>' +
                        '<option value="delete">Delete Users</option>' +
                        '<option value="add-role">Add Role</option>' +
                        '<option value="replace-role">Replace All Roles</option>' +
                    '</select> ' +
                    '<select id="bulk-role-select" style="display: none;"></select> ' +
                    '<label style="display: none;"><input type="checkbox" id="bulk-is-primary"> Make Primary Role</label> ' +
                    '<button type="button" class="button button-primary" id="apply-bulk-action">Apply</button> ' +
                    '<span id="selected-count" style="margin-left: 10px;"></span>' +
                '</div>');
                usersList.append(bulkBar);
                
                // Create users table with improved columns
                var table = $('<table class="wp-list-table widefat fixed striped">' +
                    '<thead>' +
                        '<tr>' +
                            '<th style="width: 40px;"><input type="checkbox" id="select-all-checkbox"></th>' +
                            '<th>Name</th>' +
                            '<th>Email</th>' +
                            '<th>Azure Status</th>' +
                            '<th>Current Roles</th>' +
                            '<th>Job Title</th>' +
                            '<th>Last Login</th>' +
                            '<th>Actions</th>' +
                        '</tr>' +
                    '</thead>' +
                    '<tbody id="users-table-body"></tbody>' +
                '</table>');
                usersList.append(table);
                
                var tableBody = $('#users-table-body');
                
                response.data.forEach(function(user) {
                    var isUnassigned = !user.roles;
                    var userId = ptaEscAttr(user.ID);
                    var userName = ptaEscAttr(user.display_name);
                    var rolesList = user.roles ? ptaEscHtml(user.roles) : '<em style="color: #999;">No roles assigned</em>';
                    var azureStatus = user.is_azure_user ? 
                        '<span style="color: green;">✓ Azure AD</span>' : 
                        '<span style="color: orange;">⚠ Local Only</span>';
                    
                    var jobTitle = user.job_title ? ptaEscHtml(user.job_title) : '<em style="color: #999;">Not set</em>';
                    if (user.azure_job_title) {
                        jobTitle += '<br><small>Azure AD (reference only): ' + ptaEscHtml(user.azure_job_title) + '</small>';
                    }
                    var lastLogin = user.last_login ? 
                        ptaEscHtml(new Date(user.last_login).toLocaleDateString()) : 
                        '<em style="color: #999;">Never</em>';
                    
                    var actions = '<button type="button" class="button button-small assign-role-btn" data-user-id="' + userId + '">Assign Role</button>';
                    // Show Unassign Role button only if user has roles
                    if (!isUnassigned && user.roles && user.roles.length > 0) {
                        actions += ' <button type="button" class="button button-small unassign-role-btn" data-user-id="' + userId + '" data-user-name="' + userName + '">Unassign Role</button>';
                    }
                    if (isUnassigned) {
                        actions += ' <button type="button" class="button button-small button-link-delete delete-user-btn" data-user-id="' + userId + '" data-user-name="' + userName + '">Delete</button>';
                    }
                    actions += ' <button type="button" class="button button-small edit-user-btn" data-user-id="' + userId + '" data-photo-url="' + ptaEscUrl(user.photo_url) + '">Details</button>';
                    
                    var rowClass = isUnassigned ? ' class="unassigned-user-row" style="background-color: #fff2cc;"' : '';
                    var row = $('<tr' + rowClass + '>' +
                        '<td><input type="checkbox" class="user-checkbox" value="' + userId + '"></td>' +
                        '<td><strong>' + ptaEscHtml(user.display_name) + '</strong><br><small>' + ptaEscHtml(user.user_login) + '</small></td>' +
                        '<td>' + ptaEscHtml(user.user_email) + '</td>' +
                        '<td>' + azureStatus + '</td>' +
                        '<td>' + rolesList + '</td>' +
                        '<td>' + jobTitle + '</td>' +
                        '<td>' + lastLogin + '</td>' +
                        '<td>' + actions + '</td>' +
                    '</tr>');
                    tableBody.append(row);
                });
                
                // Add summary info. Says "shown" rather than "total" because the
                // list is a filtered subset, and names the filter so the number
                // is not mistaken for the whole site.
                var summary = $('<div style="margin-top: 10px; padding: 10px; background: #f0f0f1;">' +
                    '<strong>Summary:</strong> ' + response.data.length + ' users shown' +
                    ' (role: ' + roleFilterLabel(ptaPeopleRoleFilter) + '), ' +
                    response.data.filter(function(u) { return !u.has_roles; }).length + ' with no PTA role, ' +
                    response.data.filter(function(u) { return u.is_azure_user; }).length + ' from Azure AD' +
                '</div>');
                usersList.append(summary);
                
                // Add event handlers for new functionality
                bindPeopleActions();
                bindBulkActions();
            } else {
                alert('❌ Failed to load users: ' + (response.data || 'Unknown error'));
            }
        });
        
        // Load available roles
        loadRolesForAssignment();
    }
    
    // Load roles for bulk actions
    function loadRolesForBulkActions() {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_roles',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                var bulkRoleSelect = $('#bulk-role-select');
                bulkRoleSelect.empty().append('<option value="">-- Select Role --</option>');
                
                response.data.forEach(function(role) {
                    var assignedCount = role.assigned_count || 0;
                    var available = role.max_occupants - assignedCount;
                    var statusText = available > 0 ? ' (' + available + ' available)' : ' (FULL)';
                    var disabled = available <= 0 ? 'disabled' : '';
                    bulkRoleSelect.append('<option value="' + ptaEscAttr(role.id) + '" ' + disabled + '>' + ptaEscHtml(role.name) + statusText + '</option>');
                });
            }
        });
    }
    
    // Bind bulk actions event handlers
    function bindBulkActions() {
        // Select all checkbox functionality
        $('#select-all-checkbox').on('change', function() {
            $('.user-checkbox').prop('checked', $(this).prop('checked'));
            updateBulkActionsBar();
        });
        
        // Individual checkbox functionality
        $(document).on('change', '.user-checkbox', function() {
            updateBulkActionsBar();
            
            // Update select all checkbox state
            var totalCheckboxes = $('.user-checkbox').length;
            var checkedCheckboxes = $('.user-checkbox:checked').length;
            $('#select-all-checkbox').prop('indeterminate', checkedCheckboxes > 0 && checkedCheckboxes < totalCheckboxes);
            $('#select-all-checkbox').prop('checked', checkedCheckboxes === totalCheckboxes);
        });
        
        // Bulk action selection
        $('#bulk-action-select').on('change', function() {
            var action = $(this).val();
            if (action === 'add-role' || action === 'replace-role') {
                $('#bulk-role-select, label').show();
                loadRolesForBulkActions();
            } else {
                $('#bulk-role-select, label').hide();
            }
        });
        
        // Select all/clear buttons
        $('#select-all-users').on('click', function() {
            $('.user-checkbox').prop('checked', true);
            $('#select-all-checkbox').prop('checked', true);
            updateBulkActionsBar();
        });
        
        $('#clear-selection-users').on('click', function() {
            $('.user-checkbox').prop('checked', false);
            $('#select-all-checkbox').prop('checked', false);
            updateBulkActionsBar();
        });
        
        // Apply bulk action
        $('#apply-bulk-action').on('click', function() {
            var selectedUsers = $('.user-checkbox:checked').map(function() {
                return $(this).val();
            }).get();
            
            var action = $('#bulk-action-select').val();
            
            if (selectedUsers.length === 0) {
                alert('Please select at least one user.');
                return;
            }
            
            if (!action) {
                alert('Please select an action.');
                return;
            }
            
            if (action === 'delete') {
                applyBulkDelete(selectedUsers);
            } else if (action === 'add-role' || action === 'replace-role') {
                applyBulkRoleChange(selectedUsers, action);
            }
        });
    }
    
    // Update bulk actions bar visibility and counter
    function updateBulkActionsBar() {
        var checkedCount = $('.user-checkbox:checked').length;
        var bulkBar = $('.bulk-actions-bar');
        
        if (checkedCount > 0) {
            bulkBar.show();
            $('#selected-count').text('(' + checkedCount + ' selected)');
        } else {
            bulkBar.hide();
            $('#selected-count').text('');
        }
    }
    
    // Apply bulk delete
    function applyBulkDelete(userIds) {
        if (!confirm('Are you sure you want to delete ' + userIds.length + ' user(s)?\n\nThis will:\n- Remove them from WordPress\n- Remove them from Azure AD\n- Revoke all access\n\nThis action cannot be undone.')) {
            return;
        }
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_bulk_delete_users',
            user_ids: userIds,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('✅ ' + response.data.message);
                loadUsersAndRoles(); // Refresh the list
            } else {
                alert('❌ Bulk delete failed: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    // Apply bulk role change
    function applyBulkRoleChange(userIds, actionType) {
        var roleId = $('#bulk-role-select').val();
        var isPrimary = $('#bulk-is-primary').prop('checked');
        
        if (!roleId) {
            alert('Please select a role.');
            return;
        }
        
        var actionText = actionType === 'add-role' ? 'add' : 'replace all roles with';
        var confirmText = 'Are you sure you want to ' + actionText + ' the selected role for ' + userIds.length + ' user(s)?';
        
        if (isPrimary) {
            confirmText += '\n\nThis will also set it as their primary role.';
        }
        
        if (!confirm(confirmText)) {
            return;
        }
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_bulk_change_role',
            user_ids: userIds,
            role_id: roleId,
            action_type: actionType === 'add-role' ? 'add' : 'replace',
            is_primary: isPrimary,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('✅ ' + response.data.message);
                loadUsersAndRoles(); // Refresh the list
            } else {
                alert('❌ Bulk role change failed: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    // Load roles list for management
    function loadRolesList() {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_roles',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            console.log('PTA Roles AJAX Response:', response); // Debug logging
            if (response.success && response.data && response.data.length > 0) {
                var rolesList = $('#roles-list');
                rolesList.empty();
                
                // Add header with actions
                var header = $('<div class="modal-section-header"><h4>Roles Management</h4><div class="section-actions"><select id="role-dept-filter"><option value="">All Departments</option></select><button type="button" class="button button-primary" id="add-role-btn">Add New Role</button></div></div>');
                rolesList.append(header);
                
                // Create roles table
                var table = $('<table class="wp-list-table widefat fixed striped"><thead><tr><th>Role Name</th><th>Department</th><th>Occupancy</th><th>Status</th><th>Actions</th></tr></thead><tbody id="roles-table-body"></tbody></table>');
                rolesList.append(table);
                
                var tableBody = $('#roles-table-body');
                var deptFilter = $('#role-dept-filter');
                var departments = [];
                
                response.data.forEach(function(role) {
                    // Use assigned_count (number) instead of assignments (array)
                    var assignedCount = role.assigned_count || 0;
                    var maxOccupants = role.max_occupants || 1;
                    
                    var statusClass = assignedCount >= maxOccupants ? 'filled' : (assignedCount > 0 ? 'partial' : 'open');
                    var statusText = assignedCount >= maxOccupants ? 'Filled' : (assignedCount > 0 ? 'Partially Filled' : 'Open');
                    
                    var actions = '<button type="button" class="button button-small view-role-assignments" data-role-id="' + role.id + '">View Assignments</button>';
                    actions += ' <a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-access')); ?>&amp;source=r' + Number(role.id) + '">Access rules</a>';
                    actions += ' <button type="button" class="button button-small edit-role-btn" data-role-id="' + role.id + '">Edit</button>';
                    actions += ' <button type="button" class="button button-small button-link-delete delete-role-btn" data-role-id="' + role.id + '">Delete</button>';
                    
                    var row = $('<tr><td><strong>' + role.name + '</strong><br><small>' + (role.description || '') + '</small></td><td>' + role.department_name + '</td><td>' + assignedCount + ' / ' + maxOccupants + '</td><td><span class="status-badge ' + statusClass + '">' + statusText + '</span></td><td>' + actions + '</td></tr>');
                    tableBody.append(row);
                    
                    // Collect departments for filter
                    if (departments.indexOf(role.department_name) === -1) {
                        departments.push(role.department_name);
                    }
                });
                
                // Populate department filter
                departments.sort().forEach(function(dept) {
                    deptFilter.append('<option value="' + dept + '">' + dept + '</option>');
                });
                
                // Add event handlers for new buttons
                bindRolesActions();
            } else if (response.success && response.data && response.data.length === 0) {
                // No roles found
                var rolesList = $('#roles-list');
                rolesList.empty();
                rolesList.html('<div class="notice notice-info inline"><p><strong>No roles found.</strong> Use the "Reimport Default Tables" button to load roles from the CSV file, or add roles manually using the "Add New Role" button.</p></div>');
            } else {
                // AJAX error
                var rolesList = $('#roles-list');
                rolesList.empty();
                rolesList.html('<div class="notice notice-error inline"><p><strong>Error loading roles:</strong> ' + (response.data || 'Unknown error') + '</p></div>');
                console.error('Roles loading failed:', response);
            }
        });
    }
    
    // Load departments list for management
    function loadDepartmentsList() {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_departments',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                var deptsList = $('#departments-list');
                deptsList.empty();
                
                // Create departments table (full width)
                var table = $('<table class="wp-list-table widefat fixed striped" style="width: 100%;"><thead><tr><th>Department Name</th><th>VP</th><th>Total Roles</th><th>Filled Positions</th><th>Actions</th></tr></thead><tbody id="departments-table-body"></tbody></table>');
                deptsList.append(table);
                
                var tableBody = $('#departments-table-body');
                
                response.data.forEach(function(dept) {
                    var vpName = dept.vp_info && dept.vp_info.display_name ? dept.vp_info.display_name : 'No VP assigned';
                    var vpClass = dept.vp_info ? '' : 'no-vp';
                    
                    var actions = '<button type="button" class="button button-small assign-vp-btn" data-dept-id="' + dept.id + '">Assign VP</button>';
                    actions += ' <button type="button" class="button button-small view-dept-roles" data-dept-id="' + dept.id + '">View Roles</button>';
                    actions += ' <button type="button" class="button button-small edit-dept-btn" data-dept-id="' + dept.id + '">Edit</button>';
                    actions += ' <button type="button" class="button button-small button-link-delete delete-dept-btn" data-dept-id="' + dept.id + '">Delete</button>';
                    
                    var row = $('<tr><td><strong>' + dept.name + '</strong></td><td class="' + vpClass + '">' + vpName + '</td><td>' + (dept.roles ? dept.roles.length : 0) + '</td><td>' + (dept.filled_positions || 0) + '</td><td>' + actions + '</td></tr>');
                    tableBody.append(row);
                });
                
                // Add event handlers for new buttons
                bindDepartmentsActions();
            } else {
                alert('❌ Failed to load departments: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    // Load roles for assignment dropdown
    function loadRolesForAssignment() {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_roles',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                var roleSelect = $('#assignment-role-id');
                roleSelect.empty().append('<option value="">-- Select Role --</option>');
                
                response.data.forEach(function(role) {
                    var assignedCount = role.assigned_count || 0;
                    var available = role.max_occupants - assignedCount;
                    var disabled = available <= 0 ? 'disabled' : '';
                    roleSelect.append('<option value="' + ptaEscAttr(role.id) + '" ' + disabled + '>' + ptaEscHtml(role.name) + ' (' + available + ' available)</option>');
                });
            }
        });
    }
    
    // Auto-assign VPs to departments
    function assignAllVPs() {
        if (!confirm('This will automatically assign VPs to departments where none are assigned. Continue?')) {
            return;
        }
        
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_auto_assign_vps',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('✅ VPs assigned successfully! Assigned ' + (response.data.count || 0) + ' VPs.');
                loadDepartmentsList(); // Refresh the departments list
            } else {
                alert('❌ Failed to assign VPs: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    // Bind event handlers for People actions
    // Namespaced and cleared first for the same reason as bindRolesActions():
    // this runs again on every People render, and duplicate delete handlers
    // stack up confirm() dialogs that look like one dialog refusing to close.
    function bindPeopleActions() {
        $(document).off('.ptaPeople');

        $('#people-search-input').off('.ptaPeople').on('keyup.ptaPeople', function() {
            var searchTerm = $(this).val().toLowerCase();
            $('#users-table-body tr').each(function() {
                var text = $(this).text().toLowerCase();
                $(this).toggle(text.indexOf(searchTerm) > -1);
            });
        });
        
        $(document).on('click.ptaPeople', '#add-person-btn', function() {
            // This would open a form to add a new WordPress user
            alert('Add New Person functionality would be implemented here.\nNote: Users are typically created through WordPress admin or SSO.');
        });
        
        $(document).on('click.ptaPeople', '.assign-role-btn', function() {
            var userId = $(this).data('user-id');
            $('#assignment-user-id').val(userId);
            // Set higher z-index to appear in front of other modals
            $('#role-assignment-modal').css('z-index', '10000').show();
        });
        
        // Unassign role button handler
        $(document).on('click.ptaPeople', '.unassign-role-btn', function() {
            var userId = $(this).data('user-id');
            var userName = $(this).data('user-name');
            showUnassignRoleModal(userId, userName);
        });
        
        $(document).on('click.ptaPeople', '.delete-user-btn', function() {
            var userId = $(this).data('user-id');
            var userName = $(this).data('user-name');
            
            if (!confirm('Are you sure you want to delete ' + userName + '?\n\nThis will:\n- Remove them from WordPress\n- Remove them from Azure AD\n- Revoke all access\n\nThis action cannot be undone.')) {
                return;
            }
            
            var button = $(this);
            var row = button.closest('tr');
            
            button.prop('disabled', true).text('Deleting...');
            
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_delete_user',
                user_id: userId,
                nonce: azure_plugin_ajax.nonce
            }, function(response) {
                if (response.success) {
                    alert('✅ User deleted successfully!');
                    row.fadeOut(function() {
                        row.remove();
                    });
                } else {
                    alert('❌ Failed to delete user: ' + (response.data || 'Unknown error'));
                    button.prop('disabled', false).text('Delete');
                }
            }).fail(function(xhr, status, error) {
                alert('❌ Network error: ' + error);
                button.prop('disabled', false).text('Delete');
                console.error('Delete user AJAX error:', xhr, status, error);
            });
        });
        
        $(document).on('click.ptaPeople', '.edit-user-btn', function() {
            var userId = $(this).data('user-id');
            showUserDetails(userId);
        });
    }

    function roleResponsibilityRowHtml(item) {
        item = item || {};
        var heading = item.heading || '';
        var body = item.body || '';
        return '<div class="pta-role-resp-row">' +
            '<input type="text" class="regular-text pta-resp-heading" placeholder="Heading (optional)" value="">' +
            '<textarea class="large-text pta-resp-body" rows="2" placeholder="Responsibility"></textarea>' +
            '<button type="button" class="button-link-delete" data-remove-resp>&times;</button>' +
            '</div>';
    }

    function fillRoleResponsibilityRow($row, item) {
        $row.find('.pta-resp-heading').val((item && item.heading) || '');
        $row.find('.pta-resp-body').val((item && item.body) || '');
    }

    function renderRoleResponsibilities($root, items) {
        var $list = $root.find('[data-resp-list]');
        $list.empty();
        items = $.isArray(items) ? items : [];
        if (!items.length) {
            items = [{ heading: '', body: '' }];
        }
        items.forEach(function(item) {
            var $row = $(roleResponsibilityRowHtml(item));
            $list.append($row);
            fillRoleResponsibilityRow($row, item);
        });
    }

    function collectRoleResponsibilities($root) {
        var items = [];
        $root.find('.pta-role-resp-row').each(function() {
            var heading = $.trim($(this).find('.pta-resp-heading').val() || '');
            var body = $.trim($(this).find('.pta-resp-body').val() || '');
            if (heading || body) {
                items.push({ heading: heading, body: body });
            }
        });
        return items;
    }

    function syncRoleResponsibilitiesField($form) {
        $form.find('input[name="responsibilities"]').val(JSON.stringify(collectRoleResponsibilities($form)));
    }

    $(document).on('click', '[data-add-resp]', function() {
        var $list = $(this).closest('td, .modal-body, form').find('[data-resp-list]').first();
        var $row = $(roleResponsibilityRowHtml());
        $list.append($row);
        fillRoleResponsibilityRow($row, {});
    });

    $(document).on('click', '[data-remove-resp]', function() {
        var $list = $(this).closest('[data-resp-list]');
        $(this).closest('.pta-role-resp-row').remove();
        if (!$list.find('.pta-role-resp-row').length) {
            var $row = $(roleResponsibilityRowHtml());
            $list.append($row);
            fillRoleResponsibilityRow($row, {});
        }
    });
    
    /* Bind event handlers for Roles actions.
     *
     * Called both on page load and every time the roles list re-renders, so the
     * handlers are namespaced and cleared first. Without that they accumulated
     * on document: reopening the list twice gave three copies of the delete
     * handler, so confirm() reappeared as each one fired and the dialog looked
     * like it was refreshing itself with OK and Cancel doing nothing. The
     * delegated handlers do not actually need rebinding, but #role-dept-filter
     * is recreated with the list and does. */
    function bindRolesActions() {
        $(document).off('.ptaRoles');

        $('#role-dept-filter').off('.ptaRoles').on('change.ptaRoles', function() {
            var selectedDept = $(this).val();
            $('#roles-table-body tr').each(function() {
                var deptCell = $(this).find('td:nth-child(2)').text();
                $(this).toggle(selectedDept === '' || deptCell === selectedDept);
            });
        });
        
        $(document).on('click.ptaRoles', '#add-role-btn', function() {
            showAddRoleForm();
        });
        
        $(document).on('click.ptaRoles', '.view-role-assignments', function() {
            var roleId = $(this).data('role-id');
            showRoleAssignments(roleId);
        });
        
        $(document).on('click.ptaRoles', '.edit-role-btn', function() {
            var roleId = $(this).data('role-id');
            showEditRoleForm(roleId);
        });
        
        $(document).on('click.ptaRoles', '.delete-role-btn', function() {
            var roleId = $(this).data('role-id');
            if (confirm('Are you sure you want to delete this role? This action cannot be undone.')) {
                deleteRole(roleId);
            }
        });
    }
    
    // Bind event handlers for Departments actions. Namespaced and cleared first
    // for the same reason as bindRolesActions().
    function bindDepartmentsActions() {
        $(document).off('.ptaDepts');

        $(document).on('click.ptaDepts', '#add-department-btn', function() {
            showAddDepartmentForm();
        });
        
        $(document).on('click.ptaDepts', '#auto-assign-all-vps', function() {
            assignAllVPs();
        });
        
        // Assign VP button handler
        $(document).on('click.ptaDepts', '.assign-vp-btn', function() {
            var deptId = $(this).data('dept-id');
            showAssignVPModal(deptId);
        });
        
        // View Details button on main page department cards
        $(document).on('click.ptaDepts', '.view-dept-details', function() {
            var deptId = $(this).data('dept-id');
            showDepartmentDetails(deptId);
        });
        
        $(document).on('click.ptaDepts', '.edit-dept-btn', function() {
            var deptId = $(this).data('dept-id');
            showEditDepartmentForm(deptId);
        });
        
        $(document).on('click.ptaDepts', '.delete-dept-btn', function() {
            var deptId = $(this).data('dept-id');
            if (confirm('Are you sure you want to delete this department? This action cannot be undone.')) {
                deleteDepartment(deptId);
            }
        });
        
        $(document).on('click.ptaDepts', '.view-dept-roles', function() {
            var deptId = $(this).data('dept-id');
            // Filter roles modal to show only this department's roles
            showRolesModal();
            setTimeout(function() {
                var deptName = $('[data-dept-id="' + deptId + '"]').closest('tr').find('td:first strong').text();
                $('#role-dept-filter').val(deptName).trigger('change');
            }, 500);
        });
    }
    
    // CRUD Functions
    function deleteRole(roleId) {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_delete_role',
            role_id: roleId,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('✅ Role deleted successfully!');
                loadRolesList(); // Refresh the list
            } else {
                alert('❌ Failed to delete role: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    function deleteDepartment(deptId) {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_delete_department',
            dept_id: deptId,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                alert('✅ Department deleted successfully!');
                loadDepartmentsList(); // Refresh the list
            } else {
                alert('❌ Failed to delete department: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    function showAddRoleForm() {
        // This would show a form modal to add a new role
        var formHtml = `
            <div id="add-role-form-modal" class="modal">
                <div class="modal-content">
                    <div class="modal-header">
                        <h3>Add New Role</h3>
                        <button type="button" class="modal-close">&times;</button>
                    </div>
                    <div class="modal-body">
                        <form id="add-role-form">
                            <table class="form-table">
                                <tr><th>Role Name</th><td><input type="text" name="name" required class="regular-text"></td></tr>
                                <tr><th>Department</th><td><select name="department_id" required><option value="">Select Department</option></select></td></tr>
                                <tr><th>Max Occupants</th><td><input type="number" name="max_occupants" value="1" min="1" class="small-text"></td></tr>
                                <tr><th>Description</th><td><textarea name="description" class="large-text" rows="4"></textarea></td></tr>
                                <tr><th>Time Commitment</th><td><textarea name="time_commitment" class="large-text" rows="2"></textarea></td></tr>
                                <tr><th>Main Point of Contact</th><td><input type="text" name="point_of_contact" class="regular-text"></td></tr>
                                <tr><th>Pro Tip</th><td><textarea name="pro_tip" class="large-text" rows="3"></textarea></td></tr>
                                <tr>
                                    <th>Key Responsibilities</th>
                                    <td>
                                        <div class="pta-role-resp-list" data-resp-list></div>
                                        <p><button type="button" class="button" data-add-resp>Add responsibility</button></p>
                                        <input type="hidden" name="responsibilities" value="[]">
                                    </td>
                                </tr>
                            </table>
                            <p class="submit">
                                <button type="submit" class="button button-primary">Add Role</button>
                                <button type="button" class="button modal-close">Cancel</button>
                            </p>
                        </form>
                    </div>
                </div>
            </div>
        `;
        
        $('body').append(formHtml);
        renderRoleResponsibilities($('#add-role-form'), []);
        
        // Load departments for dropdown
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_departments',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                var select = $('#add-role-form select[name="department_id"]');
                response.data.forEach(function(dept) {
                    select.append('<option value="' + dept.id + '">' + dept.name + '</option>');
                });
            }
        });
        
        $('#add-role-form-modal').show();
        
        // Handle form submission
        $('#add-role-form').submit(function(e) {
            e.preventDefault();
            syncRoleResponsibilitiesField($(this));
            var formData = $(this).serialize();
            
            $.post(azure_plugin_ajax.ajax_url, formData + '&action=pta_create_role&nonce=' + azure_plugin_ajax.nonce, function(response) {
                if (response.success) {
                    alert('✅ Role created successfully!');
                    $('#add-role-form-modal').remove();
                    loadRolesList(); // Refresh the list
                } else {
                    alert('❌ Failed to create role: ' + (response.data || 'Unknown error'));
                }
            });
        });
    }
    
    function showAddDepartmentForm() {
        // This would show a form modal to add a new department
        var formHtml = `
            <div id="add-dept-form-modal" class="modal">
                <div class="modal-content">
                    <div class="modal-header">
                        <h3>Add New Department</h3>
                        <button type="button" class="modal-close">&times;</button>
                    </div>
                    <div class="modal-body">
                        <form id="add-dept-form">
                            <table class="form-table">
                                <tr><th>Department Name</th><td><input type="text" name="name" required class="regular-text"></td></tr>
                                <tr><th>VP (Optional)</th><td><select name="vp_user_id"><option value="">No VP</option></select></td></tr>
                            </table>
                            <p class="submit">
                                <button type="submit" class="button button-primary">Add Department</button>
                                <button type="button" class="button modal-close">Cancel</button>
                            </p>
                        </form>
                    </div>
                </div>
            </div>
        `;
        
        $('#add-dept-form-modal').remove();
        $('body').append(formHtml);

        populateVPSelect($('#add-dept-form-modal').find('select[name="vp_user_id"]'), '');
        
        $('#add-dept-form-modal').show();
        
        // Handle form submission
        $('#add-dept-form').submit(function(e) {
            e.preventDefault();
            var formData = $(this).serialize();
            
            $.post(azure_plugin_ajax.ajax_url, formData + '&action=pta_create_department&nonce=' + azure_plugin_ajax.nonce, function(response) {
                if (response.success) {
                    alert('✅ Department created successfully!');
                    $('#add-dept-form-modal').remove();
                    loadDepartmentsList(); // Refresh the list
                } else {
                    alert('❌ Failed to create department: ' + (response.data || 'Unknown error'));
                }
            });
        });
    }
    
    // Show Unassign Role Modal
    function showUnassignRoleModal(userId, userName) {
        $('#unassign-user-id').val(userId);
        $('#unassign-user-info').html('Unassigning roles from: <strong>' + ptaEscHtml(userName) + '</strong>');
        $('#unassign-roles-list').html('<p class="loading">Loading roles...</p>');
        $('#unassign-select-all').prop('checked', false);
        
        // Set higher z-index to appear in front of other modals
        $('#unassign-role-modal').css('z-index', '10001').show();
        
        // Fetch user's current role assignments
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_assignments',
            user_id: userId,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success && response.data && response.data.length > 0) {
                var rolesHtml = '';
                response.data.forEach(function(assignment) {
                    var primaryBadge = assignment.is_primary ? ' <span style="color: #0073aa; font-weight: bold;">(Primary)</span>' : '';
                    rolesHtml += '<div class="unassign-role-item" style="padding: 8px; border-bottom: 1px solid #eee;">';
                    rolesHtml += '<label style="display: flex; align-items: center; gap: 10px; cursor: pointer;">';
                    rolesHtml += '<input type="checkbox" class="unassign-role-checkbox" value="' + ptaEscAttr(assignment.role_id) + '" data-role-name="' + ptaEscAttr(assignment.role_name) + '">';
                    rolesHtml += '<span><strong>' + ptaEscHtml(assignment.role_name) + '</strong>' + primaryBadge + '<br><small style="color: #666;">' + ptaEscHtml(assignment.department_name || 'No Department') + '</small></span>';
                    rolesHtml += '</label>';
                    rolesHtml += '</div>';
                });
                $('#unassign-roles-list').html(rolesHtml);
            } else {
                $('#unassign-roles-list').html('<p><em>This user has no role assignments.</em></p>');
            }
        }).fail(function() {
            $('#unassign-roles-list').html('<p style="color: red;">Failed to load role assignments.</p>');
        });
    }
    
    // Handle select all checkbox for unassign
    $('#unassign-select-all').on('change', function() {
        var isChecked = $(this).prop('checked');
        $('.unassign-role-checkbox').prop('checked', isChecked);
    });
    
    // Handle unassign role form submission
    $('#unassign-role-form').on('submit', function(e) {
        e.preventDefault();
        
        var userId = $('#unassign-user-id').val();
        var selectedRoles = [];
        var selectedRoleNames = [];
        
        $('.unassign-role-checkbox:checked').each(function() {
            selectedRoles.push($(this).val()); // This is now role_id
            selectedRoleNames.push($(this).data('role-name'));
        });
        
        if (selectedRoles.length === 0) {
            alert('Please select at least one role to unassign.');
            return;
        }
        
        var confirmMsg = 'Are you sure you want to unassign the following role(s)?\n\n';
        confirmMsg += selectedRoleNames.join('\n');
        confirmMsg += '\n\nThis action cannot be undone.';
        
        if (!confirm(confirmMsg)) {
            return;
        }
        
        var submitBtn = $(this).find('button[type="submit"]');
        var originalText = submitBtn.text();
        submitBtn.prop('disabled', true).text('Unassigning...');
        
        // Process each role removal
        var completed = 0;
        var errors = [];
        
        selectedRoles.forEach(function(roleId) {
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_remove_assignment',
                user_id: userId,
                role_id: roleId,
                nonce: azure_plugin_ajax.nonce
            }, function(response) {
                completed++;
                if (!response.success) {
                    errors.push(response.data || 'Unknown error');
                }
                
                // Check if all requests completed
                if (completed === selectedRoles.length) {
                    submitBtn.prop('disabled', false).text(originalText);
                    
                    if (errors.length === 0) {
                        alert('✅ Successfully unassigned ' + selectedRoles.length + ' role(s)!');
                        $('#unassign-role-modal').hide().css('z-index', '');
                        loadUsersList(); // Refresh the people list
                    } else {
                        alert('⚠️ Some roles could not be unassigned:\n\n' + errors.join('\n'));
                        $('#unassign-role-modal').hide().css('z-index', '');
                        loadUsersList();
                    }
                }
            }).fail(function() {
                completed++;
                errors.push('Network error');
                
                if (completed === selectedRoles.length) {
                    submitBtn.prop('disabled', false).text(originalText);
                    alert('⚠️ Some roles could not be unassigned:\n\n' + errors.join('\n'));
                    $('#unassign-role-modal').hide().css('z-index', '');
                    loadUsersList();
                }
            });
        });
    });
    
    // Close unassign modal handlers
    $('#unassign-role-modal .modal-close, #unassign-role-modal .modal-cancel').on('click', function() {
        $('#unassign-role-modal').hide().css('z-index', '');
    });
    
    function showUserDetails(userId) {
        // Fetch and display user details and role assignments
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_assignments',
            user_id: userId,
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                var assignments = response.data;
                var user = $('#users-table-body tr').find('[data-user-id="' + userId + '"]').closest('tr');
                var userName = user.find('td:nth-child(2) strong').text();
                var userEmail = user.find('td:nth-child(3)').text();
                
                var photoUrl = ($('#users-table-body .edit-user-btn').filter(function() {
                    return String($(this).data('user-id')) === String(userId);
                }).data('photo-url')) || '';

                var detailsHtml = '<div id="user-details-modal" class="modal"><div class="modal-content modal-wide"><div class="modal-header"><h3>User Details: ' + ptaEscHtml(userName) + '</h3><button type="button" class="modal-close">&times;</button></div><div class="modal-body">';
                detailsHtml += '<div class="pta-user-photo-block" style="margin-bottom:16px;display:flex;align-items:center;gap:12px;">';
                detailsHtml += '<div class="pta-user-photo-preview">';
                if (ptaEscUrl(photoUrl)) {
                    detailsHtml += '<img src="' + ptaEscUrl(photoUrl) + '" alt="" width="72" height="72" style="border-radius:50%;object-fit:cover;">';
                } else {
                    detailsHtml += '<div style="width:72px;height:72px;border-radius:50%;background:#e0e0e0;"></div>';
                }
                detailsHtml += '</div><div>';
                detailsHtml += '<button type="button" class="button" id="pta-user-photo-choose">Set photo</button> ';
                detailsHtml += '<button type="button" class="button" id="pta-user-photo-remove">Remove</button>';
                detailsHtml += '<p class="description" style="margin:6px 0 0;">This person\'s photo. Roles do not have photos — only people do. Used on the board when they hold a seat.</p>';
                detailsHtml += '</div></div>';
                detailsHtml += '<p><strong>Email:</strong> ' + ptaEscHtml(userEmail) + '</p>';
                detailsHtml += '<h4>Role Assignments:</h4>';
                
                if (assignments && assignments.length > 0) {
                    detailsHtml += '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Role</th><th>Department</th><th>Primary</th><th>Actions</th></tr></thead><tbody>';
                    assignments.forEach(function(assignment) {
                        var primaryBadge = assignment.is_primary ? '<span style="color: green;">✓ Primary</span>' : '';
                        detailsHtml += '<tr><td>' + ptaEscHtml(assignment.role_name) + '</td><td>' + ptaEscHtml(assignment.department_name) + '</td><td>' + primaryBadge + '</td>';
                        detailsHtml += '<td><button type="button" class="button button-small button-link-delete remove-assignment-btn" data-user-id="' + ptaEscAttr(userId) + '" data-role-id="' + ptaEscAttr(assignment.role_id) + '">Remove</button></td></tr>';
                    });
                    detailsHtml += '</tbody></table>';
                } else {
                    detailsHtml += '<p><em>No role assignments</em></p>';
                }
                
                detailsHtml += '</div></div></div>';
                $('body').append(detailsHtml);
                $('#user-details-modal').show();
                
                // Bind close handler
                $('#user-details-modal .modal-close').on('click', function() {
                    $('#user-details-modal').remove();
                });

                $('#pta-user-photo-choose').on('click', function() {
                    openUserPhotoPicker(userId, userName, function(url) {
                        var $preview = $('#user-details-modal .pta-user-photo-preview');
                        if (ptaEscUrl(url)) {
                            $preview.html('<img src="' + ptaEscUrl(url) + '" alt="" width="72" height="72" style="border-radius:50%;object-fit:cover;">');
                        }
                        $('#users-table-body .edit-user-btn').filter(function() {
                            return String($(this).data('user-id')) === String(userId);
                        }).data('photo-url', url);
                    });
                });
                $('#pta-user-photo-remove').on('click', function() {
                    if (!confirm('Remove this photo?')) { return; }
                    removeUserPhoto(userId, function() {
                        $('#user-details-modal .pta-user-photo-preview').html('<div style="width:72px;height:72px;border-radius:50%;background:#e0e0e0;"></div>');
                        $('#users-table-body .edit-user-btn').filter(function() {
                            return String($(this).data('user-id')) === String(userId);
                        }).data('photo-url', '');
                    });
                });
                
                // Bind remove assignment handler
                $('.remove-assignment-btn').on('click', function() {
                    var roleId = $(this).data('role-id');
                    if (confirm('Remove this role assignment?')) {
                        $.post(azure_plugin_ajax.ajax_url, {
                            action: 'pta_remove_assignment',
                            user_id: userId,
                            role_id: roleId,
                            nonce: azure_plugin_ajax.nonce
                        }, function(removeResponse) {
                            if (removeResponse.success) {
                                alert('✅ Assignment removed successfully!');
                                $('#user-details-modal').remove();
                                loadUsersAndRoles(); // Refresh
                            } else {
                                alert('❌ Failed to remove assignment: ' + (removeResponse.data || 'Unknown error'));
                            }
                        });
                    }
                });
            } else {
                alert('❌ Failed to load user details: ' + (response.data || 'Unknown error'));
            }
        });
    }
    
    /* The assignments modal, as a roster of the role's slots.
     *
     * One row per position rather than one per assignment, so the open spaces
     * are visible and fillable in place. It previously listed only the people
     * already assigned, which meant a role's vacancies were invisible here and
     * staffing one meant going out to the People screen and working backwards.
     *
     * Rebuilt in place after every change, so the counts and the remaining open
     * rows stay honest without closing and reopening. */
    function showRoleAssignments(roleId) {
        // Reopening used to append a second element with the same id, leaving
        // handlers bound to the stale copy.
        $('#role-assignments-modal').remove();

        var $modal = $(
            '<div id="role-assignments-modal" class="modal" style="z-index: 10002;">' +
                '<div class="modal-content modal-wide">' +
                    '<div class="modal-header">' +
                        '<h3 class="roster-title">Assignments</h3>' +
                        '<button type="button" class="modal-close">&times;</button>' +
                    '</div>' +
                    '<div class="modal-body">' +
                        '<div class="roster-summary" style="margin-bottom: 12px;"></div>' +
                        '<div class="roster-body"><p><em>Loading…</em></p></div>' +
                    '</div>' +
                '</div>' +
            '</div>'
        );

        $('body').append($modal);
        $modal.show();

        // Scoped to this modal. The previous version bound to every .modal-close
        // on the page, so closing an unrelated modal also tore this one down.
        $modal.find('.modal-close').on('click', function() {
            $modal.remove();
        });

        loadRoleRoster(roleId, $modal);
    }

    function loadRoleRoster(roleId, $modal) {
        var $body = $modal.find('.roster-body');

        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_role_roster',
            role_id: roleId,
            nonce: azure_plugin_ajax.nonce
        }).done(function(response) {
            if (!response || !response.success) {
                $body.html($('<p>').css('color', '#b32d2e').text(
                    'Could not load this role: ' + ((response && response.data) || 'unknown error')
                ));
                return;
            }

            renderRoleRoster(response.data, $modal);
        }).fail(function(xhr, status, error) {
            console.error('pta_get_role_roster failed:', status, error, xhr && xhr.responseText);
            $body.html($('<p>').css('color', '#b32d2e').text(
                'Could not load this role (' + (status || 'error') + ') — see browser console'
            ));
        });
    }

    function renderRoleRoster(data, $modal) {
        var role = data.role;
        var assignments = data.assignments || [];
        var roleId = role.id;

        // Shared by every picker in this render, then discarded with it.
        var userCache = {};

        /* Who already holds this role. Passed to the pickers so the same person
         * cannot be offered for it twice; it does not affect their availability
         * for any other role. */
        var holderIds = assignments.map(function(a) { return a.user_id; });

        $modal.find('.roster-title').text('Assignments for: ' + role.name);

        var open = role.open_positions;
        $modal.find('.roster-summary').html('').append(
            $('<div>').append(
                $('<strong>').text(role.assigned_count + ' of ' + role.max_occupants + ' filled'),
                $('<span>').css({ 'margin-left': '10px' })
                    .addClass('status-badge ' + (open > 0 ? 'open' : 'filled'))
                    .text(open > 0 ? open + ' open' : 'Fully staffed'),
                $('<div>').css({ 'margin-top': '4px', color: '#666', 'font-size': '12px' })
                    .text(role.department_name || '')
            )
        );

        /* Says out loud that this seat is the department's VP. Filling it also
         * sets who the org chart shows and who Azure AD records as the manager
         * of everyone in that department, which the role name alone does not
         * convey. */
        if (role.vp_for_department) {
            $modal.find('.roster-summary').append(
                $('<div class="notice notice-info inline">')
                    .css({ margin: '8px 0 0', padding: '6px 10px' })
                    .append(
                        $('<p>').css({ margin: 0, 'font-size': '12px' }).append(
                            'Whoever holds this position is the VP of ',
                            $('<strong>').text(role.vp_for_department),
                            ' — it sets the department VP, the org chart and the Azure AD manager.'
                        )
                    )
            );
        }

        var $table = $('<table class="wp-list-table widefat striped">' +
            '<thead><tr>' +
                '<th style="width: 40px;">#</th>' +
                '<th>Person</th>' +
                '<th style="width: 90px;">Primary</th>' +
                '<th>Actions</th>' +
            '</tr></thead><tbody></tbody></table>');

        var $tbody = $table.find('tbody');

        assignments.forEach(function(assignment, index) {
            $tbody.append(buildFilledRow(assignment, index + 1, roleId, $modal, userCache, holderIds));
        });

        // One row per remaining space, each independently fillable, so a role
        // with three vacancies shows three.
        for (var slot = 0; slot < open; slot++) {
            $tbody.append(buildOpenRow(assignments.length + slot + 1, roleId, $modal, userCache, holderIds));
        }

        $modal.find('.roster-body').html('').append($table);
    }

    function buildFilledRow(assignment, position, roleId, $modal, userCache, holderIds) {
        var $row = $('<tr>');

        $row.append($('<td>').text(position));
        var $thumb = assignment.photo_url
            ? $('<img>').attr({ src: assignment.photo_url, alt: '', width: 40, height: 40 }).css({
                borderRadius: '50%', objectFit: 'cover', verticalAlign: 'middle', marginRight: '8px'
            })
            : $('<span>').css({
                display: 'inline-block', width: 40, height: 40, borderRadius: '50%',
                background: '#e0e0e0', verticalAlign: 'middle', marginRight: '8px'
            });
        $row.append(
            $('<td>').append(
                $thumb,
                $('<strong>').text(assignment.display_name),
                $('<br>'),
                $('<small>').text(assignment.user_email)
            )
        );
        $row.append(
            $('<td>').append(
                assignment.is_primary
                    ? $('<span>').css('color', 'green').text('✓ Primary')
                    : $('<span>').css('color', '#999').text('—')
            )
        );

        var $change = $('<button type="button" class="button button-small">').text('Change');
        var $photo = $('<button type="button" class="button button-small">')
            .css('margin-left', '4px').text(assignment.photo_url ? 'Change photo' : 'Add photo');
        var $remove = $('<button type="button" class="button button-small button-link-delete">')
            .css('margin-left', '4px').text('Remove');

        $change.on('click', function() {
            showChangeHolderRow($row, assignment, position, roleId, $modal, userCache, holderIds);
        });

        $photo.on('click', function() {
            openUserPhotoPicker(assignment.user_id, assignment.display_name, function() {
                loadRoleRoster(roleId, $modal);
            });
        });

        $remove.on('click', function() {
            if (!confirm('Remove ' + assignment.display_name + ' from this role?')) { return; }

            $remove.prop('disabled', true).text('Removing…');

            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_remove_assignment',
                user_id: assignment.user_id,
                role_id: roleId,
                nonce: azure_plugin_ajax.nonce
            }).done(function(res) {
                if (!res || !res.success) {
                    $remove.prop('disabled', false).text('Remove');
                    alert('❌ Failed to remove: ' + ((res && res.data) || 'Unknown error'));
                    return;
                }
                // Reloaded rather than just dropping the row, so the counts and
                // the new open slot appear without reopening the modal.
                loadRoleRoster(roleId, $modal);
                loadRolesList();
            }).fail(function(xhr, status) {
                $remove.prop('disabled', false).text('Remove');
                alert('❌ Network error removing assignment (' + (status || 'error') + ')');
            });
        });

        $row.append($('<td>').append($change, $photo, $remove));

        return $row;
    }

    /* Turns a filled row into a picker pre-selected to the current holder, so
     * handing a role over is one step instead of remove-then-find-then-add. */
    function showChangeHolderRow($row, assignment, position, roleId, $modal, userCache, holderIds) {
        var $cell = $('<td colspan="3">');
        var $select = $('<select>').css({ width: '100%', 'max-width': '420px', 'min-width': '200px' });
        var $primary = $('<label>').css({ 'margin-left': '10px', 'font-size': '12px' }).append(
            $('<input type="checkbox">').prop('checked', !!assignment.is_primary),
            ' Primary'
        );

        var $save = $('<button type="button" class="button button-primary button-small">')
            .css('margin-left', '8px').text('Save');
        var $cancel = $('<button type="button" class="button button-small">')
            .css('margin-left', '4px').text('Cancel');

        $cell.append($select, $primary, $save, $cancel);

        $row.empty().append($('<td>').text(position), $cell);

        populateUserSelect($select, {
            selectedId: assignment.user_id,
            emptyLabel: '-- Select a person --',
            cache: userCache,
            // The person being changed stays; the role's other holders drop out.
            excludeIds: holderIds
        });

        $cancel.on('click', function() {
            loadRoleRoster(roleId, $modal);
        });

        $save.on('click', function() {
            var newUserId = $select.val();

            if (!newUserId) {
                alert('Pick someone, or use Remove to leave the position open.');
                return;
            }

            $save.prop('disabled', true).text('Saving…');

            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_replace_assignment',
                role_id: roleId,
                old_user_id: assignment.user_id,
                new_user_id: newUserId,
                is_primary: $primary.find('input').is(':checked') ? 1 : 0,
                nonce: azure_plugin_ajax.nonce
            }).done(function(res) {
                if (!res || !res.success) {
                    $save.prop('disabled', false).text('Save');
                    alert('❌ Failed to change: ' + ((res && res.data) || 'Unknown error'));
                    return;
                }
                loadRoleRoster(roleId, $modal);
                loadRolesList();
            }).fail(function(xhr, status) {
                $save.prop('disabled', false).text('Save');
                alert('❌ Network error changing assignment (' + (status || 'error') + ')');
            });
        });
    }

    function buildOpenRow(position, roleId, $modal, userCache, holderIds) {
        var $row = $('<tr>').css('background-color', '#fff8e5');

        $row.append($('<td>').text(position));

        var $select = $('<select>').css({ width: '100%', 'max-width': '420px', 'min-width': '200px' });
        var $primary = $('<label>').css({ 'margin-left': '10px', 'font-size': '12px' }).append(
            $('<input type="checkbox">'),
            ' Primary'
        );

        $row.append($('<td colspan="2">').append(
            $('<em>').css({ color: '#8a6d3b', display: 'block', 'margin-bottom': '4px' }).text('Open position'),
            $select,
            $primary
        ));

        var $assign = $('<button type="button" class="button button-primary button-small">').text('Assign');

        $assign.on('click', function() {
            var userId = $select.val();

            if (!userId) {
                alert('Choose a person to assign to this position.');
                return;
            }

            $assign.prop('disabled', true).text('Assigning…');

            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_assign_role',
                user_id: userId,
                role_id: roleId,
                is_primary: $primary.find('input').is(':checked') ? 1 : 0,
                nonce: azure_plugin_ajax.nonce
            }).done(function(res) {
                if (!res || !res.success) {
                    $assign.prop('disabled', false).text('Assign');
                    alert('❌ Failed to assign: ' + ((res && res.data) || 'Unknown error'));
                    return;
                }
                loadRoleRoster(roleId, $modal);
                loadRolesList();
            }).fail(function(xhr, status) {
                $assign.prop('disabled', false).text('Assign');
                alert('❌ Network error assigning role (' + (status || 'error') + ')');
            });
        });

        $row.append($('<td>').append($assign));

        // Defaults to Azure AD accounts, which is who holds a PTA role.
        populateUserSelect($select, {
            emptyLabel: '-- Choose a person --',
            cache: userCache,
            excludeIds: holderIds
        });

        return $row;
    }
    
    function showEditRoleForm(roleId) {
        // Remove any existing edit role modal first
        $('#edit-role-form-modal').remove();
        
        // Fetch role data and departments in parallel
        var roleData = null;
        var departmentsData = null;
        
        // Get role data
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_roles',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (!response.success) {
                alert('Failed to load role data');
                return;
            }
            
            // Find the role
            roleData = response.data.find(function(r) { return r.id == roleId; });
            if (!roleData) {
                alert('Role not found');
                return;
            }
            
            // Check if we have both data sets
            if (departmentsData !== null) {
                renderEditRoleForm(roleData, departmentsData);
            }
        });
        
        // Get departments data
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_departments',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (response.success) {
                departmentsData = response.data;
                
                // Check if we have both data sets
                if (roleData !== null) {
                    renderEditRoleForm(roleData, departmentsData);
                }
            }
        });
    }
    
    function renderEditRoleForm(role, departments) {
        // Build department options HTML
        var deptOptionsHtml = '<option value="">-- Select Department --</option>';
        departments.forEach(function(dept) {
            var selected = dept.id == role.department_id ? 'selected' : '';
            deptOptionsHtml += '<option value="' + dept.id + '" ' + selected + '>' + dept.name + '</option>';
        });
        deptOptionsHtml += '<option value="new">➕ Create New Department...</option>';
        
        // Create edit form modal
        var formHtml = `
            <div id="edit-role-form-modal" class="modal" style="z-index: 10001;">
                <div class="modal-content modal-wide">
                    <div class="modal-header">
                        <h3>Edit Role: ${role.name}</h3>
                        <button type="button" class="modal-close">&times;</button>
                    </div>
                    <div class="modal-body">
                        <form id="edit-role-form" onsubmit="return false;" method="post">
                            <input type="hidden" name="role_id" value="${role.id}">
                            <table class="form-table">
                                <tr>
                                    <th>Role Name</th>
                                    <td><input type="text" name="name" value="${role.name}" required class="regular-text"></td>
                                </tr>
                                <tr>
                                    <th>Department</th>
                                    <td>
                                        <select name="department_id" id="edit-role-department" required style="min-width: 250px;">
                                            ${deptOptionsHtml}
                                        </select>
                                        <div id="new-dept-fields" style="display: none; margin-top: 10px;">
                                            <input type="text" id="new-dept-name" placeholder="New department name" class="regular-text" style="margin-bottom: 5px;">
                                            <button type="button" class="button" id="create-new-dept-btn">Create Department</button>
                                        </div>
                                    </td>
                                </tr>
                                <tr>
                                    <th>Max Occupants</th>
                                    <td><input type="number" name="max_occupants" value="${role.max_occupants}" min="1" class="small-text"></td>
                                </tr>
                                <tr>
                                    <th>Description</th>
                                    <td><textarea name="description" class="large-text" rows="4"></textarea></td>
                                </tr>
                                <tr>
                                    <th>Time Commitment</th>
                                    <td><textarea name="time_commitment" class="large-text" rows="2"></textarea></td>
                                </tr>
                                <tr>
                                    <th>Main Point of Contact</th>
                                    <td><input type="text" name="point_of_contact" class="regular-text"></td>
                                </tr>
                                <tr>
                                    <th>Pro Tip</th>
                                    <td><textarea name="pro_tip" class="large-text" rows="3"></textarea></td>
                                </tr>
                                <tr>
                                    <th>Key Responsibilities</th>
                                    <td>
                                        <div class="pta-role-resp-list" data-resp-list></div>
                                        <p><button type="button" class="button" data-add-resp>Add responsibility</button></p>
                                        <input type="hidden" name="responsibilities" value="[]">
                                    </td>
                                </tr>
                                <tr>
                                    <th>O365 Groups</th>
                                    <td>
                                        <div class="pta-role-group-add">
                                            <select id="edit-role-o365-group" style="min-width: 250px;">
                                                <option value="">-- Loading groups... --</option>
                                            </select>
                                            <button type="button" class="button" id="edit-role-add-group">Add</button>
                                        </div>
                                        <ul id="edit-role-group-mappings" class="pta-role-group-mappings">
                                            <li class="pta-mapping-empty">Loading mappings…</li>
                                        </ul>
                                        <p class="description">A role can map to more than one group. People in this role are synced into every mapped group. Adding or removing here saves immediately.</p>
                                    </td>
                                </tr>
                            </table>
                            <p class="submit" style="display: flex; gap: 10px;">
                                <button type="button" id="save-role-btn" class="button button-primary" style="min-width: 120px;">Save Changes</button>
                                <button type="button" class="button modal-close" style="min-width: 120px;">Cancel</button>
                            </p>
                        </form>
                    </div>
                </div>
            </div>
        `;
        
        // Remove any existing modal first (safety check)
        $('#edit-role-form-modal').remove();
        
        $('body').append(formHtml);

        var $editForm = $('#edit-role-form');
        $editForm.find('[name="description"]').val(role.description || '');
        $editForm.find('[name="time_commitment"]').val(role.time_commitment || '');
        $editForm.find('[name="point_of_contact"]').val(role.point_of_contact || '');
        $editForm.find('[name="pro_tip"]').val(role.pro_tip || '');
        renderRoleResponsibilities($editForm, role.responsibilities || []);
        
        // O365 mappings are edited in place on this list. Save Changes does
        // not touch them — the previous save path replaced every mapping with
        // the one dropdown value, which hid existing mappings and could wipe
        // extras.
        var $groupSelect = $('#edit-role-o365-group');
        var roleGroupMappings = [];
        var allO365Groups = [];

        function mappingLabel(m) {
            var name = m.group_name || 'Unnamed group';
            if (m.mail) {
                name += ' (' + m.mail + ')';
            }
            if (m.label) {
                name += ' — ' + m.label;
            }
            return name;
        }

        function mappedGroupIds() {
            return roleGroupMappings.map(function(m) { return String(m.group_id); });
        }

        function fillGroupDropdown() {
            var taken = mappedGroupIds();
            var opts = '<option value="">-- Add an O365 group --</option>';
            allO365Groups.forEach(function(g) {
                if (taken.indexOf(String(g.group_id)) !== -1) {
                    return;
                }
                var label = g.display_name + (g.mail ? ' (' + g.mail + ')' : '');
                opts += '<option value="' + $('<div>').text(g.group_id).html() + '">'
                    + $('<div>').text(label).html() + '</option>';
            });
            $groupSelect.html(opts);
        }

        function renderRoleGroupMappings() {
            var $list = $('#edit-role-group-mappings');
            $list.empty();
            if (!roleGroupMappings.length) {
                $list.append($('<li class="pta-mapping-empty">').text('No O365 groups mapped to this role.'));
                fillGroupDropdown();
                return;
            }
            roleGroupMappings.forEach(function(m) {
                var $li = $('<li class="pta-role-group-mapping">');
                $li.append($('<span class="pta-mapping-badge">').text('Active'));
                $li.append($('<span class="pta-mapping-name">').text(mappingLabel(m)));
                var $x = $('<button type="button" class="pta-mapping-remove" aria-label="Remove mapping">&times;</button>');
                $x.on('click', function() {
                    if (!confirm('Remove the mapping to "' + (m.group_name || 'this group') + '"?\n\nPeople in this role will no longer be synced into that Office 365 group.')) {
                        return;
                    }
                    $x.prop('disabled', true);
                    $.post(azure_plugin_ajax.ajax_url, {
                        action: 'pta_delete_group_mapping',
                        mapping_id: m.id,
                        nonce: azure_plugin_ajax.nonce
                    }).done(function(res) {
                        if (!res || !res.success) {
                            $x.prop('disabled', false);
                            alert('❌ Failed to remove mapping: ' + ((res && res.data) || 'unknown error'));
                            return;
                        }
                        loadRoleGroupMappings();
                    }).fail(function() {
                        $x.prop('disabled', false);
                        alert('❌ Network error removing mapping');
                    });
                });
                $li.append($x);
                $list.append($li);
            });
            fillGroupDropdown();
        }

        function loadRoleGroupMappings() {
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_get_role_group_mapping',
                role_id: role.id,
                nonce: azure_plugin_ajax.nonce
            }).done(function(resp) {
                roleGroupMappings = (resp && resp.success && Array.isArray(resp.data)) ? resp.data : [];
                renderRoleGroupMappings();
            }).fail(function() {
                roleGroupMappings = [];
                $('#edit-role-group-mappings').html(
                    '<li class="pta-mapping-empty">Could not load group mappings.</li>'
                );
            });
        }

        function addRoleGroupMapping() {
            var groupId = $groupSelect.val();
            if (!groupId) {
                alert('Choose an O365 group to add.');
                return;
            }
            var $add = $('#edit-role-add-group');
            $add.prop('disabled', true);
            $groupSelect.prop('disabled', true);
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_create_group_mapping',
                nonce: azure_plugin_ajax.nonce,
                target_type: 'role',
                target_id: role.id,
                o365_group_id: groupId,
                is_required: 1
            }).done(function(res) {
                $add.prop('disabled', false);
                $groupSelect.prop('disabled', false);
                if (!res || !res.success) {
                    alert('❌ Failed to add mapping: ' + ((res && res.data) || 'unknown error'));
                    return;
                }
                $groupSelect.val('');
                loadRoleGroupMappings();
            }).fail(function() {
                $add.prop('disabled', false);
                $groupSelect.prop('disabled', false);
                alert('❌ Network error adding mapping');
            });
        }

        $('#edit-role-add-group').on('click', addRoleGroupMapping);
        $groupSelect.on('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                addRoleGroupMapping();
            }
        });

        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_o365_groups',
            nonce: azure_plugin_ajax.nonce
        }).done(function(resp) {
            allO365Groups = (resp && resp.success && resp.data) ? resp.data : [];
            fillGroupDropdown();
            loadRoleGroupMappings();
        }).fail(function() {
            $groupSelect.html('<option value="">-- Failed to load groups --</option>');
            loadRoleGroupMappings();
        });

        // Handle "Create New Department" option
        $('#edit-role-department').on('change', function() {
            if ($(this).val() === 'new') {
                $('#new-dept-fields').show();
                $(this).prop('required', false);
            } else {
                $('#new-dept-fields').hide();
                $(this).prop('required', true);
            }
        });
        
        // Handle create new department button
        $('#create-new-dept-btn').on('click', function() {
            var newDeptName = $('#new-dept-name').val().trim();
            if (!newDeptName) {
                alert('Please enter a department name');
                return;
            }
            
            var btn = $(this);
            btn.prop('disabled', true).text('Creating...');
            
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_create_department',
                name: newDeptName,
                nonce: azure_plugin_ajax.nonce
            }, function(response) {
                btn.prop('disabled', false).text('Create Department');
                
                if (response.success) {
                    // Add new department to dropdown and select it
                    var newDeptId = response.data.dept_id;
                    $('#edit-role-department option[value="new"]').before(
                        '<option value="' + newDeptId + '" selected>' + newDeptName + '</option>'
                    );
                    $('#edit-role-department').val(newDeptId).prop('required', true);
                    $('#new-dept-fields').hide();
                    $('#new-dept-name').val('');
                    alert('✅ Department created successfully!');
                } else {
                    alert('❌ Failed to create department: ' + (response.data || 'Unknown error'));
                }
            }).fail(function() {
                btn.prop('disabled', false).text('Create Department');
                alert('❌ Network error occurred');
            });
        });
        
        // Get references to the modal elements
        var $modal = $('#edit-role-form-modal');
        var $saveBtn = $modal.find('#save-role-btn');
        var $closeButtons = $modal.find('.modal-close');
        var $modalContent = $modal.find('.modal-content');
        
        // Close on clicking X or Cancel button
        $closeButtons.on('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            $modal.remove();
        });
        
        // Close on clicking overlay background (outside modal content)
        $modal.on('click', function(e) {
            if (e.target === this) {
                $modal.remove();
            }
        });
        
        // Prevent clicks inside modal content from closing
        $modalContent.on('click', function(e) {
            e.stopPropagation();
        });
        
        // Save button click handler
        $saveBtn.on('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            
            var $btn = $(this);
            var $form = $('#edit-role-form');
            var roleId = $form.find('[name="role_id"]').val();
            var deptVal = $form.find('[name="department_id"]').val();
            
            console.log('Save button clicked. Role ID:', roleId, 'Dept:', deptVal);
            
            if (!deptVal || deptVal === 'new') {
                alert('Please select a department');
                return false;
            }
            
            syncRoleResponsibilitiesField($form);
            var formData = {
                action: 'pta_update_role',
                nonce: azure_plugin_ajax.nonce,
                role_id: roleId,
                name: $form.find('[name="name"]').val(),
                department_id: deptVal,
                max_occupants: $form.find('[name="max_occupants"]').val(),
                description: $form.find('[name="description"]').val(),
                time_commitment: $form.find('[name="time_commitment"]').val(),
                point_of_contact: $form.find('[name="point_of_contact"]').val(),
                pro_tip: $form.find('[name="pro_tip"]').val(),
                responsibilities: $form.find('[name="responsibilities"]').val()
            };
            
            console.log('Saving role with data:', formData);
            
            // Disable button to prevent double submission
            $btn.prop('disabled', true).text('Saving...');
                
            $.post(azure_plugin_ajax.ajax_url, formData, function(updateResponse) {
                console.log('Update response:', updateResponse);
                if (!updateResponse.success) {
                    $btn.prop('disabled', false).text('Save Changes');
                    alert('❌ Failed to update role: ' + (updateResponse.data || 'Unknown error'));
                    return;
                }

                alert('✅ Role updated successfully!');
                $modal.remove();
                loadRolesList();
            }).fail(function(xhr, status, error) {
                $btn.prop('disabled', false).text('Save Changes');
                console.error('Edit role AJAX error:', xhr, status, error);
                console.error('Response:', xhr.responseText);
                alert('❌ Network error: ' + error);
            });
            
            return false;
        });
    }
    
    /* Fill a VP <select> from pta_get_users.
     *
     * Centralised because the three department forms each had their own copy and
     * they disagreed about failure. The assign-VP picker sat on "Loading
     * users..." forever whenever the request did not come back, because nothing
     * handled that case, and the edit form left a completely empty <select>
     * because it only added its placeholder inside the success branch. Both
     * looked like a hang rather than a failure. */
    /* The role filter is injected next to the <select> rather than written into
     * each modal's markup: the three pickers are built in three separate places
     * (two JS templates and one PHP form) and duplicated controls would drift
     * apart, which is how the loading logic diverged in the first place. */
    function ensureUserRoleFilter($select, opts) {
        var $existing = $select.parent().find('.pta-user-role-filter');
        if ($existing.length) { return $existing; }

        var $filter = buildRoleFilterSelect('pta-user-role-filter', ptaDefaultRoleFilter)
            .css({ display: 'block', 'margin-bottom': '6px' });

        $select.before(
            $('<label>')
                .css({ display: 'block', 'margin-bottom': '6px', 'font-size': '12px' })
                .text('Filter by role: ')
                .append($filter)
        );

        $filter.on('change', function() {
            // Keeps whoever is selected, so changing filter cannot lose the
            // person already chosen.
            populateUserSelect($select, $.extend({}, opts, {
                selectedId: $select.val() || opts.selectedId,
                roleFilter: $(this).val()
            }));
        });

        return $filter;
    }

    /* Fill a user <select> from pta_get_users, with the role filter attached.
     *
     * opts: { selectedId, roleFilter, emptyLabel, showFilter }
     *
     * Generic rather than VP-specific because this is the third place needing a
     * user picker. The first two each had their own copy and disagreed about
     * failure: one sat on "Loading users..." forever when the request did not
     * come back, the other left an empty <select> because it only added its
     * placeholder on success. Both looked like a hang rather than an error. */
    function populateUserSelect($select, opts) {
        if (!$select.length) { return; }

        opts = opts || {};
        var selectedId = opts.selectedId || '';
        var emptyLabel = typeof opts.emptyLabel === 'string' ? opts.emptyLabel : '-- Select a person --';
        var roleFilter = opts.roleFilter;

        if (opts.showFilter !== false) {
            var $filter = ensureUserRoleFilter($select, opts);
            if (typeof roleFilter === 'undefined' || roleFilter === null) {
                roleFilter = $filter.val() || ptaDefaultRoleFilter;
            }
            $filter.val(roleFilter);
        } else if (typeof roleFilter === 'undefined' || roleFilter === null) {
            roleFilter = ptaDefaultRoleFilter;
        }

        $select.prop('disabled', true).html('<option value="">Loading users…</option>');

        var params = {
            action: 'pta_get_users',
            nonce: azure_plugin_ajax.nonce,
            wp_role: roleFilter,
            // Asks for the current holder explicitly so the filter cannot drop them.
            include_user_id: selectedId || 0
        };

        /* Callers rendering several pickers at once pass a shared cache so they
         * issue one request instead of one per picker — a role with five open
         * positions was otherwise fetching the same user list five times. The
         * cache is owned by the caller and lives for one render, so an assignment
         * cannot leave a picker offering someone who has just been placed. */
        var request;
        if (opts.cache) {
            var key = roleFilter + '|' + (selectedId || 0);
            if (!opts.cache[key]) {
                opts.cache[key] = $.post(azure_plugin_ajax.ajax_url, params);
            }
            request = opts.cache[key];
        } else {
            request = $.post(azure_plugin_ajax.ajax_url, params);
        }

        return request.done(function(response) {
            $select.empty().prop('disabled', false);

            if (!response || !response.success) {
                var reason = (response && response.data) ? response.data : 'unknown error';
                $select.append($('<option>', { value: '', text: 'Could not load users: ' + reason }));
                return;
            }

            $select.append($('<option>', { value: '', text: emptyLabel }));

            var users = (response.data || []).slice();
            var matchedFilter = users.length;

            /* Only people already holding *this* role are dropped, and never the
             * one being edited. Holding several different roles is normal and
             * must not take someone out of the pool — but the same role twice is
             * rejected server-side, so offering it is an action that can only
             * fail. */
            if (opts.excludeIds && opts.excludeIds.length) {
                var excluded = opts.excludeIds.map(String);
                users = users.filter(function(user) {
                    return String(user.ID) === String(selectedId)
                        || excluded.indexOf(String(user.ID)) === -1;
                });
            }

            /* Alphabetical, so a person keeps their place in the list after being
             * given a role. The endpoint sorts users with no PTA role first,
             * which suits the People list but in a picker means anyone you just
             * assigned jumps to the bottom and reads as having disappeared. */
            users.sort(function(a, b) {
                return String(a.display_name || '').localeCompare(String(b.display_name || ''));
            });

            if (!users.length) {
                // Distinguishes the two reasons a picker can come back empty, so
                // it does not look like the load failure it used to be mistaken
                // for, and does not blame the filter when exclusion emptied it.
                $select.append($('<option>', {
                    value: '',
                    disabled: true,
                    text: matchedFilter > 0
                        ? 'Everyone in this role filter already holds this role'
                        : 'No users have this WordPress role — widen the filter above'
                }));
                return;
            }

            var ptsa = [], other = [];
            users.forEach(function(user) {
                (user.is_ptsa_account ? ptsa : other).push(user);
            });

            // Board addresses first: the list can be every user rather than the
            // handful on the azuread role, and the person wanted is nearly
            // always one of them.
            [['PTSA accounts', ptsa], ['Other users', other]].forEach(function(group) {
                if (!group[1].length) { return; }
                var $group = $('<optgroup>', { label: group[0] + ' (' + group[1].length + ')' });
                group[1].forEach(function(user) {
                    var label = user.display_name + ' (' + user.user_email + ')';

                    /* Flags what someone already holds instead of hiding them.
                     * Holding more than one role is normal, but it should be a
                     * visible choice when staffing rather than a surprise. */
                    if (user.assignments_count > 0) {
                        label += ' · holds ' + user.assignments_count
                            + (user.assignments_count === 1 ? ' role' : ' roles');
                    }

                    // Built as nodes, not concatenated HTML, so a display name
                    // or address containing markup cannot break the picker.
                    $group.append($('<option>', {
                        value: user.ID,
                        text: label,
                        title: user.roles || '',
                        selected: String(selectedId) === String(user.ID)
                    }));
                });
                $select.append($group);
            });

            if (typeof opts.onLoaded === 'function') {
                opts.onLoaded($select, users);
            }
        }).fail(function(xhr, status, error) {
            console.error('pta_get_users failed:', status, error, xhr && xhr.responseText);
            $select.empty().prop('disabled', false).append($('<option>', {
                value: '',
                text: 'Could not load users (' + (status || 'error') + ') — see browser console'
            }));
        });
    }

    function populateVPSelect($select, selectedId, roleFilter) {
        return populateUserSelect($select, {
            selectedId: selectedId,
            roleFilter: roleFilter,
            emptyLabel: '-- No VP Assigned --'
        });
    }

    // Show Assign VP Modal
    function showAssignVPModal(deptId) {
        // Fetch department data first
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_departments',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (!response.success) {
                alert('Failed to load department data');
                return;
            }
            
            // Find the department
            var dept = response.data.find(function(d) { return d.id == deptId; });
            if (!dept) {
                alert('Department not found');
                return;
            }
            
            var currentVP = dept.vp_info ? dept.vp_info.display_name + ' (' + dept.vp_info.user_email + ')' : 'None';
            
            // Create assign VP modal
            var modalHtml = `
                <div id="assign-vp-modal" class="modal" style="z-index: 10001;">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h3>Assign VP for: ${dept.name}</h3>
                            <button type="button" class="modal-close">&times;</button>
                        </div>
                        <div class="modal-body">
                            <p><strong>Current VP:</strong> ${currentVP}</p>
                            <form id="assign-vp-form">
                                <input type="hidden" name="dept_id" value="${dept.id}">
                                <table class="form-table">
                                    <tr>
                                        <th>Select VP</th>
                                        <td>
                                            <select name="vp_user_id" id="assign-vp-select" required style="min-width: 300px;">
                                                <option value="">Loading users...</option>
                                            </select>
                                        </td>
                                    </tr>
                                </table>
                                <p class="submit">
                                    <button type="submit" class="button button-primary">Assign VP</button>
                                    <button type="button" class="button modal-close">Cancel</button>
                                </p>
                            </form>
                        </div>
                    </div>
                </div>
            `;
            
            // Reopening appended a second element with the same id, and the
            // dropdown lookup then found the stale one, leaving the visible
            // modal stuck on its placeholder.
            $('#assign-vp-modal').remove();
            $('body').append(modalHtml);

            populateVPSelect($('#assign-vp-modal').find('#assign-vp-select'), dept.vp_user_id);

            $('#assign-vp-modal').show();
            
            // Bind close handler
            $('#assign-vp-modal .modal-close').on('click', function() {
                $('#assign-vp-modal').remove();
            });
            
            // Bind form submit
            $('#assign-vp-form').on('submit', function(e) {
                e.preventDefault();
                
                var vpUserId = $('#assign-vp-select').val();
                
                $.post(azure_plugin_ajax.ajax_url, {
                    action: 'pta_update_department',
                    nonce: azure_plugin_ajax.nonce,
                    dept_id: deptId,
                    name: dept.name,
                    vp_user_id: vpUserId || 0
                }, function(updateResponse) {
                    if (updateResponse.success) {
                        alert('✅ VP assigned successfully!');
                        $('#assign-vp-modal').remove();
                        loadDepartmentsList(); // Refresh the departments list
                        location.reload(); // Also refresh the main page
                    } else {
                        alert('❌ Failed to assign VP: ' + (updateResponse.data || 'Unknown error'));
                    }
                });
            });
        });
    }
    
    function showEditDepartmentForm(deptId) {
        // Fetch department data first
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_departments',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (!response.success) {
                alert('Failed to load department data');
                return;
            }
            
            // Find the department
            var dept = response.data.find(function(d) { return d.id == deptId; });
            if (!dept) {
                alert('Department not found');
                return;
            }
            
            // Create edit form modal
            var formHtml = `
                <div id="edit-dept-form-modal" class="modal" style="z-index: 10001;">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h3>Edit Department: ${dept.name}</h3>
                            <button type="button" class="modal-close">&times;</button>
                        </div>
                        <div class="modal-body">
                            <form id="edit-dept-form">
                                <input type="hidden" name="dept_id" value="${dept.id}">
                                <table class="form-table">
                                    <tr>
                                        <th>Department Name</th>
                                        <td><input type="text" name="name" value="${dept.name}" required class="regular-text"></td>
                                    </tr>
                                    <tr>
                                        <th>VP (Vice President)</th>
                                        <td><select name="vp_user_id" id="edit-dept-vp"></select></td>
                                    </tr>
                                    <tr>
                                        <th>O365 Group</th>
                                        <td>
                                            <select name="o365_group_id" id="edit-dept-o365-group">
                                                <option value="">-- No O365 Group --</option>
                                            </select>
                                            <p class="description">Assign an Office 365 group email to this department.</p>
                                        </td>
                                    </tr>
                                </table>
                                <p class="submit">
                                    <button type="submit" class="button button-primary">Save Changes</button>
                                    <button type="button" class="button modal-close">Cancel</button>
                                </p>
                            </form>
                        </div>
                    </div>
                </div>
            `;
            
            $('#edit-dept-form-modal').remove();
            $('body').append(formHtml);

            populateVPSelect($('#edit-dept-form-modal').find('#edit-dept-vp'), dept.vp_user_id);

            // Load O365 groups and current department mapping in parallel
            var currentGroupId = '';
            $.post(azure_plugin_ajax.ajax_url, {
                action: 'pta_get_department_group_mapping',
                nonce: azure_plugin_ajax.nonce,
                dept_id: deptId
            }, function(mappingResponse) {
                if (mappingResponse.success && mappingResponse.data) {
                    currentGroupId = mappingResponse.data.group_id || '';
                }
                // Now load all O365 groups and pre-select the current one
                $.post(azure_plugin_ajax.ajax_url, {
                    action: 'pta_get_o365_groups',
                    nonce: azure_plugin_ajax.nonce
                }, function(groupsResponse) {
                    if (groupsResponse.success) {
                        var groupSelect = $('#edit-dept-o365-group');
                        groupsResponse.data.forEach(function(group) {
                            var selected = (currentGroupId === group.group_id) ? 'selected' : '';
                            var label = group.display_name + (group.mail ? ' (' + group.mail + ')' : '');
                            groupSelect.append('<option value="' + group.group_id + '" ' + selected + '>' + label + '</option>');
                        });
                    }
                });
            });

            $('#edit-dept-form-modal').show();
            
            // Bind close handler
            $('#edit-dept-form-modal .modal-close').on('click', function() {
                $('#edit-dept-form-modal').remove();
            });
            
            // Bind form submit
            $('#edit-dept-form').on('submit', function(e) {
                e.preventDefault();

                var selectedGroupId = $(this).find('[name="o365_group_id"]').val();
                
                var formData = {
                    action: 'pta_update_department',
                    nonce: azure_plugin_ajax.nonce,
                    dept_id: deptId,
                    name: $(this).find('[name="name"]').val(),
                    vp_user_id: $(this).find('[name="vp_user_id"]').val() || 0
                };
                
                $.post(azure_plugin_ajax.ajax_url, formData, function(updateResponse) {
                    if (!updateResponse.success) {
                        alert('❌ Failed to update department: ' + (updateResponse.data || 'Unknown error'));
                        return;
                    }
                    // Save O365 group mapping
                    $.post(azure_plugin_ajax.ajax_url, {
                        action: 'pta_set_department_group',
                        nonce: azure_plugin_ajax.nonce,
                        dept_id: deptId,
                        o365_group_id: selectedGroupId || ''
                    }, function(groupResponse) {
                        if (groupResponse.success) {
                            alert('✅ Department updated successfully!');
                        } else {
                            alert('✅ Department saved but O365 group update failed: ' + (groupResponse.data || 'Unknown error'));
                        }
                        $('#edit-dept-form-modal').remove();
                        location.reload();
                    });
                });
            });
        });
    }
    
    // Show Department Details Modal (from View Details button on main page)
    function showDepartmentDetails(deptId) {
        $.post(azure_plugin_ajax.ajax_url, {
            action: 'pta_get_departments',
            nonce: azure_plugin_ajax.nonce
        }, function(response) {
            if (!response.success) {
                alert('Failed to load department data');
                return;
            }
            
            // Find the department
            var dept = response.data.find(function(d) { return d.id == deptId; });
            if (!dept) {
                alert('Department not found');
                return;
            }
            
            // Calculate stats
            var totalRoles = dept.roles ? dept.roles.length : 0;
            var filledRoles = 0;
            var totalAssignments = 0;
            var openPositions = 0;
            
            if (dept.roles) {
                dept.roles.forEach(function(role) {
                    var assignedCount = role.assigned_count || 0;
                    totalAssignments += assignedCount;
                    if (assignedCount >= role.max_occupants) {
                        filledRoles++;
                    }
                    openPositions += Math.max(0, role.max_occupants - assignedCount);
                });
            }
            
            var vpName = dept.vp_info ? dept.vp_info.display_name : '<em>No VP Assigned</em>';
            var vpEmail = dept.vp_info ? ' (' + dept.vp_info.user_email + ')' : '';
            
            // Build roles table
            var rolesHtml = '';
            if (dept.roles && dept.roles.length > 0) {
                rolesHtml = '<table class="wp-list-table widefat fixed striped"><thead><tr><th>Role</th><th>Occupancy</th><th>Status</th><th>Assigned To</th></tr></thead><tbody>';
                dept.roles.forEach(function(role) {
                    var assignedCount = role.assigned_count || 0;
                    var statusClass = assignedCount >= role.max_occupants ? 'filled' : (assignedCount > 0 ? 'partial' : 'open');
                    var statusText = assignedCount >= role.max_occupants ? 'Filled' : (assignedCount > 0 ? 'Partial' : 'Open');
                    
                    var assignedNames = [];
                    if (role.assignments && role.assignments.length > 0) {
                        role.assignments.forEach(function(a) {
                            assignedNames.push(a.display_name || a.name || 'Unknown');
                        });
                    }
                    var assignedText = assignedNames.length > 0 ? assignedNames.join(', ') : '<em>None</em>';
                    
                    rolesHtml += '<tr>';
                    rolesHtml += '<td><strong>' + role.name + '</strong></td>';
                    rolesHtml += '<td>' + assignedCount + ' / ' + role.max_occupants + '</td>';
                    rolesHtml += '<td><span class="status-badge ' + statusClass + '">' + statusText + '</span></td>';
                    rolesHtml += '<td>' + assignedText + '</td>';
                    rolesHtml += '</tr>';
                });
                rolesHtml += '</tbody></table>';
            } else {
                rolesHtml = '<p><em>No roles defined for this department</em></p>';
            }
            
            // Create modal
            var modalHtml = `
                <div id="dept-details-modal" class="modal" style="z-index: 10000;">
                    <div class="modal-content modal-wide">
                        <div class="modal-header">
                            <h3>Department: ${dept.name}</h3>
                            <button type="button" class="modal-close">&times;</button>
                        </div>
                        <div class="modal-body">
                            <!-- Department Info -->
                            <div class="dept-details-section" style="margin-bottom: 20px; padding: 15px; background: #f9f9f9; border-radius: 4px;">
                                <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 20px;">
                                    <div>
                                        <strong>VP:</strong> ${vpName}${vpEmail}
                                    </div>
                                    <div>
                                        <strong>Roles:</strong> ${totalRoles} (${filledRoles} filled)
                                    </div>
                                    <div>
                                        <strong>Assignments:</strong> ${totalAssignments}
                                    </div>
                                    <div>
                                        <strong>Open Positions:</strong> ${openPositions}
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Action Buttons -->
                            <div class="dept-details-actions" style="margin-bottom: 20px; display: flex; gap: 10px; flex-wrap: wrap;">
                                <button type="button" class="button button-primary dept-edit-btn" data-dept-id="${dept.id}">
                                    <span class="dashicons dashicons-edit" style="vertical-align: middle;"></span> Edit Department
                                </button>
                                <button type="button" class="button dept-manage-roles-btn" data-dept-id="${dept.id}">
                                    <span class="dashicons dashicons-businessperson" style="vertical-align: middle;"></span> Manage Roles
                                </button>
                                <button type="button" class="button dept-manage-assignments-btn" data-dept-id="${dept.id}">
                                    <span class="dashicons dashicons-admin-users" style="vertical-align: middle;"></span> Manage Assignments
                                </button>
                                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=azure-plugin-access')); ?>&amp;source=d${Number(dept.id)}">
                                    Department members &amp; access
                                </a>
                                <a href="${azure_plugin_ajax.admin_url || '/wp-admin/'}admin.php?page=azure-plugin-pta-groups&dept=${dept.id}" class="button">
                                    <span class="dashicons dashicons-admin-network" style="vertical-align: middle;"></span> O365 Group Mappings
                                </a>
                            </div>
                            
                            <!-- Roles Table -->
                            <h4>Roles & Assignments</h4>
                            ${rolesHtml}
                        </div>
                    </div>
                </div>
            `;
            
            $('body').append(modalHtml);
            $('#dept-details-modal').show();
            
            // Bind close handler
            $('#dept-details-modal .modal-close').on('click', function() {
                $('#dept-details-modal').remove();
            });
            
            // Bind action buttons
            $('#dept-details-modal .dept-edit-btn').on('click', function() {
                $('#dept-details-modal').remove();
                showEditDepartmentForm(deptId);
            });
            
            $('#dept-details-modal .dept-manage-roles-btn').on('click', function() {
                $('#dept-details-modal').remove();
                showRolesModal();
                // Filter to this department after modal loads
                setTimeout(function() {
                    $('#role-dept-filter').val(dept.name).trigger('change');
                }, 500);
            });
            
            $('#dept-details-modal .dept-manage-assignments-btn').on('click', function() {
                $('#dept-details-modal').remove();
                showPeopleModal();
            });
        });
    }
    
    // PTA module toggle: the actual AJAX save is handled by admin.js via the
    // shared `.module-toggle[data-module="pta"]` handler. Here we only toggle
    // the "disabled" warning banner visibility when the user flips the switch.
    $(document).on('change', '.module-toggle[data-module="pta"]', function() {
        var enabled = $(this).is(':checked');
        if (enabled) {
            $('.pta-disabled-notice').fadeOut();
        } else {
            $('.pta-disabled-notice').fadeIn();
        }
    });
});
</script>

<style>
/* PTA Page - Enhanced Contrast Styles */
.pta-stats-section {
    margin-bottom: 30px;
}

.pta-actions-section {
    margin-bottom: 30px;
}

.action-buttons {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: stretch;
}

.action-buttons .button,
.action-buttons a.button {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center;
    gap: 6px;
    white-space: nowrap;
    padding: 0 12px;
    height: 30px;
    line-height: 28px;
}

.action-buttons .button .dashicons,
.action-buttons a.button .dashicons {
    display: inline-block;
    width: 20px;
    height: 20px;
    font-size: 20px;
    line-height: 20px;
    vertical-align: middle;
    margin: 0;
    padding: 0;
    position: relative;
    top: 0;
}

.user-actions .button .dashicons,
.button .dashicons {
    vertical-align: middle;
    line-height: 1;
}

.sync-stats {
    margin-top: 20px;
    padding: 15px;
    background: #f9f9f9 !important;
    color: #333 !important;
    border: 1px solid #ddd;
    border-radius: 4px;
}

.sync-stats h3 {
    margin-top: 0;
    color: #333 !important;
}

.sync-stats-grid {
    display: flex;
    gap: 20px;
}

.sync-stat {
    text-align: center;
    padding: 10px;
    border-radius: 4px;
    min-width: 80px;
}

.sync-stat.pending {
    background: #fff3cd;
    color: #856404 !important;
}

.sync-stat.failed {
    background: #f8d7da;
    color: #721c24 !important;
}

.sync-stat.completed {
    background: #d4edda;
    color: #155724 !important;
}

.sync-stat .number {
    display: block;
    font-size: 24px;
    font-weight: bold;
}

.sync-stat .label {
    font-size: 12px;
}

.unassigned-users-section {
    background: #fff3cd !important;
    color: #856404 !important;
    border: 1px solid #ffeaa7;
    border-radius: 8px;
    padding: 20px;
    margin-bottom: 30px;
}

.unassigned-users-section h3 {
    color: #856404 !important;
}

.unassigned-users-list {
    margin-top: 15px;
}

.unassigned-user {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 15px;
    background: white !important;
    color: #333 !important;
    border: 1px solid #ddd;
    border-radius: 4px;
    margin-bottom: 10px;
}

.user-info strong {
    color: #0073aa !important;
}

.user-email {
    color: #666 !important;
    margin-left: 10px;
}

.user-registered {
    color: #999 !important;
    font-size: 12px;
    margin-left: 10px;
}

.user-actions {
    display: flex;
    gap: 10px;
    align-items: center;
}

.user-actions .button {
    display: inline-flex;
    align-items: center;
    gap: 5px;
}

.departments-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
    margin-top: 15px;
}

.department-card {
    background: #fff !important;
    color: #333 !important;
    border: 1px solid #ddd;
    border-radius: 8px;
    padding: 20px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.dept-header h3 {
    margin: 0 0 10px 0;
    color: #0073aa !important;
}

.dept-vp {
    font-size: 14px;
    color: #666 !important;
}

.dept-vp.no-vp {
    color: #dc3232 !important;
    font-style: italic;
}

.dept-stats {
    display: flex;
    justify-content: space-between;
    margin: 15px 0;
    padding: 10px 0;
    border-top: 1px solid #eee;
    border-bottom: 1px solid #eee;
}

.dept-stat {
    text-align: center;
}

.dept-stat .stat-number {
    display: block;
    font-size: 20px;
    font-weight: bold;
    color: #0073aa !important;
}

.dept-stat .stat-label {
    font-size: 12px;
    color: #666 !important;
}

.dept-roles h4 {
    margin: 15px 0 10px 0;
    font-size: 14px;
    color: #333 !important;
}

.roles-list {
    max-height: 150px;
    overflow-y: auto;
}

.role-item {
    display: flex;
    justify-content: space-between;
    padding: 5px 0;
    border-bottom: 1px solid #f0f0f0;
    color: #333 !important;
}

.role-item:last-child {
    border-bottom: none;
}

.role-name {
    font-size: 13px;
    color: #333 !important;
}

.role-status {
    font-size: 12px;
    font-weight: bold;
}

.role-item.filled .role-status {
    color: #46b450;
}

.role-item.partial .role-status {
    color: #ffb900;
}

.role-item.open .role-status {
    color: #dc3232;
}

.more-roles {
    text-align: center;
    padding: 10px;
    font-size: 12px;
    color: #666;
    font-style: italic;
}

.dept-actions {
    margin-top: 15px;
    text-align: center;
}

.sync-queue-section {
    margin-top: 30px;
}

/* Modal Styles */
.modal {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
    z-index: 9999;
    display: flex;
    align-items: center;
    justify-content: center;
}

.modal-content {
    background: #fff !important;
    color: #333 !important;
    border-radius: 8px;
    box-sizing: border-box;
    max-width: min(640px, calc(100vw - 48px));
    width: min(640px, calc(100vw - 48px));
    max-height: min(80vh, calc(100vh - 48px));
    overflow: auto;
}

.modal-content.modal-wide {
    max-width: min(1200px, calc(100vw - 48px));
    width: min(1200px, calc(100vw - 48px));
}

#role-assignments-modal td:last-child,
#role-assignments-modal th:last-child {
    white-space: nowrap;
    width: 1%;
}

.modal .form-actions,
.modal p.submit {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.pta-role-group-add {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
}

.pta-role-group-mappings {
    list-style: none;
    margin: 10px 0 6px;
    padding: 0;
}

.pta-role-group-mapping {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    margin-bottom: 4px;
    background: #f6f7f7;
    border: 1px solid #dcdcde;
    border-radius: 4px;
}

.pta-mapping-badge {
    flex-shrink: 0;
    font-size: 11px;
    font-weight: 600;
    text-transform: uppercase;
    color: #1e7e34;
    background: #d4edda;
    padding: 2px 6px;
    border-radius: 3px;
}

.pta-mapping-name {
    flex: 1;
    min-width: 0;
    color: #1d2327;
}

.pta-mapping-remove {
    flex-shrink: 0;
    width: 28px;
    height: 28px;
    padding: 0;
    border: none;
    background: transparent;
    color: #b32d2e;
    font-size: 22px;
    line-height: 1;
    cursor: pointer;
    border-radius: 4px;
}

.pta-mapping-remove:hover,
.pta-mapping-remove:focus {
    background: #b32d2e;
    color: #fff;
}

.pta-mapping-empty {
    color: #646970;
    font-style: italic;
    padding: 4px 0;
}

.modal-header {
    background: #fff !important;
    color: #333 !important;
    padding: 20px;
    border-bottom: 1px solid #eee;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.modal-header h2 {
    margin: 0;
    color: #333 !important;
}

.modal-close {
    background: none;
    border: none;
    font-size: 24px;
    cursor: pointer;
    padding: 0;
    width: 30px;
    height: 30px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #333 !important;
}

.modal-body {
    background: #fff !important;
    color: #333 !important;
    padding: 20px;
}

.form-field {
    margin-bottom: 20px;
}

.form-field label {
    display: block;
    margin-bottom: 5px;
    font-weight: 600;
    color: #333 !important;
}

.form-field select,
.form-field input[type="text"],
.form-field input[type="password"],
.form-field input[type="email"],
.form-field input[type="number"],
.form-field input[type="url"],
.form-field input[type="search"] {
    width: 100%;
    padding: 8px;
    border: 1px solid #ddd;
    border-radius: 4px;
    background: #fff !important;
    color: #333 !important;
}

.form-field .description {
    font-size: 12px;
    color: #666 !important;
    margin-top: 5px;
}

.form-actions {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    margin-top: 20px;
}

/* React App Placeholder - Enhanced Contrast */
.pta-app-placeholder {
    text-align: center;
    padding: 40px;
    background: #f9f9f9 !important;
    color: #333 !important;
    border: 1px solid #ddd;
    border-radius: 8px;
}

.pta-app-placeholder h3 {
    color: #333 !important;
}

.pta-app-loading {
    text-align: center;
    padding: 40px;
    background: #fff !important;
    color: #333 !important;
}

.loading-spinner {
    border: 4px solid #f3f3f3;
    border-top: 4px solid #0073aa;
    border-radius: 50%;
    width: 40px;
    height: 40px;
    animation: spin 1s linear infinite;
    margin: 0 auto 20px;
}

@keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}

/* Responsive Design */
@media (max-width: 768px) {
    .departments-grid {
        grid-template-columns: 1fr;
    }
    
    .unassigned-user {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
    }
    
    .dept-stats {
        flex-direction: column;
        gap: 10px;
    }
    
    .sync-stats-grid {
        flex-direction: column;
        gap: 10px;
    }
}

/* CRUD Modal Enhancements */
.modal-section-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    padding: 15px;
    background: #f9f9f9 !important;
    color: #333 !important;
    border-radius: 4px;
    border: 1px solid #ddd;
}

.modal-section-header h4 {
    margin: 0;
    color: #0073aa !important;
    font-size: 16px;
}

.section-actions {
    display: flex;
    gap: 10px;
    align-items: center;
}

.section-actions .search-input {
    min-width: 200px;
    color: #333 !important;
    background: #fff !important;
}

/* Status Badges */
.status-badge {
    padding: 3px 8px;
    border-radius: 3px;
    font-size: 12px;
    font-weight: 500;
    text-transform: uppercase;
}

.status-badge.filled {
    background: #d4edda !important;
    color: #155724 !important;
    border: 1px solid #c3e6cb;
}

.status-badge.partial {
    background: #fff3cd !important;
    color: #856404 !important;
    border: 1px solid #ffeaa7;
}

.status-badge.open {
    background: #f8d7da !important;
    color: #721c24 !important;
    border: 1px solid #f5c6cb;
}

/* Table Enhancements */
.wp-list-table th, .wp-list-table td {
    color: #333 !important;
    background: #fff !important;
}

.unassigned-user-row {
    background-color: #fff8dc !important;
}

.no-vp {
    color: #dc3232 !important;
    font-style: italic;
}

/* Form Modal Styles */
.modal .form-table th {
    color: #333 !important;
    font-weight: 600;
    background: #f9f9f9 !important;
}

.modal .form-table input[type="text"],
.modal .form-table input[type="password"],
.modal .form-table input[type="email"],
.modal .form-table input[type="number"],
.modal .form-table input[type="url"],
.modal .form-table input[type="search"],
.modal .form-table select,
.modal .form-table textarea {
    color: #333 !important;
    background: #fff !important;
    border: 1px solid #ddd;
}

/* Button Spacing */
.button-small {
    margin-right: 5px;
}

@media (max-width: 768px) {
    .modal-section-header {
        flex-direction: column;
        gap: 10px;
    }
    
    .section-actions {
        width: 100%;
        justify-content: space-between;
    }
    
    .wp-list-table {
        font-size: 12px;
    }
    
    .wp-list-table td:nth-child(4),
    .wp-list-table th:nth-child(4) {
        display: none; /* Hide status column on mobile */
    }
}

/* PTA Shortcodes Section */
.pta-shortcodes-section {
    background: #fff;
    padding: 20px;
    border: 1px solid #ccd0d4;
    border-radius: 8px;
    margin: 20px 0;
}

.pta-shortcodes-section h2 {
    color: #333;
    border-bottom: 2px solid #007cba;
    padding-bottom: 10px;
    margin-bottom: 20px;
}

.shortcode-examples {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(450px, 1fr));
    gap: 20px;
    margin-bottom: 30px;
}

.shortcode-example {
    background: #f9f9f9;
    border: 1px solid #e1e1e1;
    border-radius: 6px;
    padding: 15px;
}

.shortcode-example h4 {
    margin: 0 0 10px 0;
    color: #007cba;
    font-size: 16px;
}

.shortcode-example code {
    display: block;
    background: #2c3e50;
    color: #e74c3c;
    padding: 10px;
    border-radius: 4px;
    margin: 10px 0;
    font-family: 'Courier New', monospace;
    font-size: 13px;
    word-wrap: break-word;
    overflow-x: auto;
}

.shortcode-example p {
    margin: 10px 0 5px 0;
    font-weight: 600;
    color: #333;
}

.shortcode-example ul {
    margin: 0;
    padding-left: 20px;
}

.shortcode-example li {
    margin-bottom: 5px;
    font-size: 14px;
    line-height: 1.4;
}

.shortcode-example li strong {
    color: #007cba;
}






@media (max-width: 768px) {
    .shortcode-examples {
        grid-template-columns: 1fr;
    }
    
    .shortcode-example {
        padding: 12px;
    }
    
    .shortcode-example code {
        font-size: 11px;
    }
}
</style>
