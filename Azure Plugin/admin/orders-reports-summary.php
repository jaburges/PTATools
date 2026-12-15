<?php
/** Fixed, read-only views. Never pass request-selected columns to the report builder here. */
if (!defined('ABSPATH')) {
    exit;
}
if (!isset($subtab) || !isset(Azure_Orders_Reports_Module::allowed_views()[$subtab])) {
    wp_die(esc_html__('Forbidden', 'azure-plugin'), 403);
}

if ($subtab === 'totals') {
    $config = array(
        'granularity' => 'order',
        'date_range' => array('preset' => 'this_school_year'),
        'filters' => array('statuses' => array('processing', 'completed', 'refunded')),
    );
    $totals = array();
    $count = 0;
    foreach ((new Azure_Orders_Reports_Query())->iter($config) as list($order)) {
        $currency = $order->get_currency();
        if (!isset($totals[$currency])) {
            $totals[$currency] = array('count' => 0, 'gross' => 0, 'refunds' => 0);
        }
        $totals[$currency]['count']++;
        $totals[$currency]['gross'] += (float) $order->get_total();
        $totals[$currency]['refunds'] += (float) $order->get_total_refunded();
        $count++;
    }
    ?>
    <h2><?php esc_html_e('School-year sales totals', 'azure-plugin'); ?></h2>
    <p><?php esc_html_e('Processing, completed and refunded orders created since August 1, grouped by currency.', 'azure-plugin'); ?></p>
    <?php if ($count >= Azure_Orders_Reports_Query::HARD_ROW_CAP): ?>
        <p><?php esc_html_e('Report limit reached. These totals may be incomplete.', 'azure-plugin'); ?></p>
    <?php elseif (!$count): ?>
        <p><?php esc_html_e('No matching orders.', 'azure-plugin'); ?></p>
    <?php endif; ?>
    <table class="widefat striped">
        <thead><tr>
            <?php foreach (array(__('Currency', 'azure-plugin'), __('Orders', 'azure-plugin'), __('Gross', 'azure-plugin'), __('Refunded', 'azure-plugin'), __('Net', 'azure-plugin')) as $heading): ?>
                <th><?php echo esc_html($heading); ?></th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($totals as $currency => $values): ?>
            <tr>
                <td><?php echo esc_html($currency); ?></td>
                <td><?php echo (int) $values['count']; ?></td>
                <td><?php echo esc_html(number_format_i18n($values['gross'], 2)); ?></td>
                <td><?php echo esc_html(number_format_i18n($values['refunds'], 2)); ?></td>
                <td><?php echo esc_html(number_format_i18n($values['gross'] - $values['refunds'], 2)); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    return;
}

if ($subtab !== 'review') {
    wp_die(esc_html__('Forbidden', 'azure-plugin'), 403);
}
$page_num = max(1, (int) ($_GET['order_page'] ?? 1));
$results = wc_get_orders(array(
    'type' => 'shop_order',
    'paginate' => true,
    'limit' => 50,
    'page' => $page_num,
    'orderby' => 'date',
    'order' => 'DESC',
));
$base_url = admin_url('admin.php?page=azure-plugin-selling-reports&subtab=review&order_page=');
?>
<h2><?php esc_html_e('Order reconciliation', 'azure-plugin'); ?></h2>
<table class="widefat striped">
    <thead><tr>
        <?php foreach (array(__('Order', 'azure-plugin'), __('Created', 'azure-plugin'), __('Status', 'azure-plugin'), __('Method', 'azure-plugin'), __('Transaction', 'azure-plugin'), __('Total', 'azure-plugin'), __('Refunded', 'azure-plugin')) as $heading): ?>
            <th><?php echo esc_html($heading); ?></th>
        <?php endforeach; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($results->orders as $order): ?>
        <tr>
            <td>#<?php echo esc_html($order->get_order_number()); ?></td>
            <td><?php echo esc_html($order->get_date_created() ? $order->get_date_created()->date('Y-m-d') : '—'); ?></td>
            <td><?php echo esc_html($order->get_status()); ?></td>
            <td><?php echo esc_html($order->get_payment_method_title()); ?></td>
            <td><?php echo esc_html($order->get_transaction_id()); ?></td>
            <td><?php echo esc_html($order->get_total() . ' ' . $order->get_currency()); ?></td>
            <td><?php echo esc_html($order->get_total_refunded() . ' ' . $order->get_currency()); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<p>
    <?php if ($page_num > 1): ?>
        <a class="button" href="<?php echo esc_url($base_url . ($page_num - 1)); ?>"><?php esc_html_e('Previous', 'azure-plugin'); ?></a>
    <?php endif; ?>
    <?php if ($page_num < $results->max_num_pages): ?>
        <a class="button" href="<?php echo esc_url($base_url . ($page_num + 1)); ?>"><?php esc_html_e('Next', 'azure-plugin'); ?></a>
    <?php endif; ?>
</p>
