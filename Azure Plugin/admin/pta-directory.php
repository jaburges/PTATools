<?php
if (!defined('ABSPATH')) {
    return;
}
?>
<div class="wrap">
    <h1><?php echo current_user_can('pta_directory_view') ? 'PTA officer directory' : 'PTA duty proposals'; ?></h1>
    <?php if (!class_exists('Azure_PTA_Manager')) : ?>
        <p>The PTA directory is unavailable.</p>
    <?php else : ?>
        <?php include __DIR__ . '/pta-duty-proposals.php'; ?>
        <?php foreach (Azure_PTA_Manager::get_instance()->get_directory() as $department) : ?>
            <h2><?php echo esc_html($department['name']); ?></h2>
            <?php if ($department['vp_user']) : ?>
                <p>VP: <?php echo esc_html($department['vp_user']['display_name']); ?></p>
            <?php endif; ?>
            <table class="widefat striped">
                <thead><tr><th scope="col">Role</th><th scope="col">Assigned to</th><th scope="col">Vacancies</th></tr></thead>
                <tbody>
                <?php foreach ($department['roles'] as $role) : ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($role['name']); ?></th>
                        <td><?php
                            $names = array_column(array_column($role['assignments'], 'user'), 'display_name');
                            echo $names ? esc_html(implode(', ', $names)) : '—';
                        ?></td>
                        <td><?php echo (int) $role['vacancy_count']; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
