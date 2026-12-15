<?php
if (!defined('ABSPATH')) {
    exit;
}

// One private note per proposer per site. Notes are never assignment records
// and have no automated approval path, even for an administrator.
$proposal_key = '_pta_duty_proposal_' . get_current_blog_id();
if (!Azure_PTA_Roster_Access::can_manage()) {
    if (!current_user_can('pta_assignment_propose')) {
        return;
    }
    $proposer_id = get_current_user_id();
    $note = (string) get_user_meta($proposer_id, $proposal_key, true);
    if (isset($_POST['pta_proposal'])) {
        check_admin_referer('pta_propose_duty');
        $new_note = sanitize_textarea_field(wp_unslash($_POST['pta_proposal']));
        if ($new_note === '' || (function_exists('mb_strlen') ? mb_strlen($new_note) : strlen($new_note)) > 500) {
            echo '<p>Please enter a short proposal (up to 500 characters).</p>';
        } elseif ($new_note === $note || update_user_meta($proposer_id, $proposal_key, wp_slash($new_note))) {
            $note = $new_note;
            echo '<p>Proposal saved for administrator review. No assignments changed.</p>';
        } else {
            echo '<p>Could not save your proposal.</p>';
        }
    }
    ?>
    <form method="post">
        <?php wp_nonce_field('pta_propose_duty'); ?>
        <p><label for="pta-proposal">Suggest a duty change for administrator review. This replaces your previous suggestion.</label></p>
        <textarea id="pta-proposal" name="pta_proposal" class="large-text" rows="3" maxlength="500" required><?php echo esc_textarea($note); ?></textarea>
        <p><button type="submit" class="button">Submit proposal</button></p>
    </form>
    <?php
    return;
}

if (isset($_POST['pta_dismiss_proposal'])) {
    $proposer_id = absint($_POST['pta_dismiss_proposal']);
    $note = (string) get_user_meta($proposer_id, $proposal_key, true);
    // A stale review page cannot dismiss a newer submission.
    check_admin_referer('pta_dismiss_' . $proposer_id . '_' . md5($note));
    delete_user_meta($proposer_id, $proposal_key, $note);
}
$proposers = get_users(array('meta_key' => $proposal_key, 'fields' => array('ID', 'display_name')));
if (!$proposers) {
    return;
}
?>
<h2>Duty proposals</h2>
<p>Review each suggestion and make any approved changes in Manage People. Dismissing a proposal only removes the note.</p>
<?php foreach ($proposers as $proposer) :
    $note = (string) get_user_meta($proposer->ID, $proposal_key, true);
    ?>
    <form method="post">
        <?php wp_nonce_field('pta_dismiss_' . $proposer->ID . '_' . md5($note)); ?>
        <p><strong><?php echo esc_html($proposer->display_name); ?>:</strong> <?php echo esc_html($note); ?>
            <button type="submit" class="button" name="pta_dismiss_proposal" value="<?php echo (int) $proposer->ID; ?>">Dismiss</button>
        </p>
    </form>
<?php endforeach; ?>
