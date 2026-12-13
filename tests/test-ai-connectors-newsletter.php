<?php
require_once __DIR__ . '/newsletter-mcp-fixture.php';
$t = new TestRunner('AI Connectors newsletter drafts');
$html = '<html><head><style>.blue{color:blue}</style></head><body><table width="600"><tr><td>'
    . '<h1 class="blue">Welcome</h1><p>Hello</p></td></tr><tr><td><a href="{{unsubscribe_url}}">Unsubscribe</a></td></tr></table></body></html>';
$id = array('id' => 1);
newsletter_fixture(null, $html);
$list = newsletter_rpc('nl_list_newsletters', array('search' => 'December 12'));
$t->equals('December 12th newsletter test', $list['newsletters'][0]['title'], 'find campaign by name');
$t->check(strpos(wp_json_encode($list), 'never-return-this') === false, 'no archive token in listing');
$t->check(isset(newsletter_rpc('nl_list_block_types', array())['types']['section']), 'section schema');
$draft = newsletter_rpc('nl_get_newsletter', $id);
$t->equals(array('heading', 'text'), array_column($draft['blocks'], 'type'), 'ordered body blocks without footer');
$heading = $draft['blocks'][0]['block_id'];
$text = $draft['blocks'][1]['block_id'];
$initial = $id + array('revision' => $draft['revision']);
$updated = newsletter_rpc('nl_update_block', $initial + array('block_id' => $heading, 'fields' => array('title' => '<b>Winter</b> & Spring')));
$t->equals('Winter & Spring', $updated['block']['fields']['title'], 'plain title sanitized and preserved');
$t->equals('newsletter_conflict', newsletter_rpc('nl_update_meta', $initial + array('subject' => 'stale'), true)['code'], 'stale metadata rejected');
newsletter_rpc('nl_update_meta', $id + array('subject' => 'no revision'), true);
$write = $id + array('revision' => $updated['revision']);
$added = newsletter_rpc('nl_add_block', $write + array('after_block_id' => $heading, 'type' => 'section', 'fields' => array(
    'title' => 'Book Fair', 'what_html' => '<strong onclick="bad()">Visit us</strong><script></script>',
    'when' => '3 pm', 'where' => 'Gym', 'button_label' => 'RSVP', 'button_url' => 'mailto:pta@example.test',
    'image_id' => 22, 'alt' => 'Books', 'layout_side' => 'right',
)));
$section = $added['block']['block_id'];
$draft = newsletter_rpc('nl_get_newsletter', $id);
$t->equals(array($heading, $section, $text), array_column($draft['blocks'], 'block_id'), 'insert preserves sibling IDs across reload');
$fields = $draft['blocks'][1]['fields'];
$t->equals('right', $fields['layout_side'], 'swap image and copy columns');
$t->equals('Gym', $fields['where'], 'section detail field retained');
$t->equals('https://example.test/uploads/fair.jpg', $fields['image_url'], 'media ID resolved');
$t->check(!empty($kses_called) && $fields['what_html'] === '<strong>Visit us</strong>', 'rich content runs through KSES and keeps formatting');
$write = $id + array('revision' => $draft['revision']);
foreach (array(array('status' => 'scheduled'), array('image_url' => 'file:///image'),
    array('button_url' => 'javascript:alert(1)'), array('button_url' => '//outside.test'),
    array('what_html' => '[posts]'), array('what_html' => '&#91;posts]'), array('what_html' => '{{unsubscribe_url}}'),
    array('alt' => ''), array('image_id' => -2), array('title' => array('no'))) as $invalid) {
    $error = newsletter_rpc('nl_update_block', $write + array('block_id' => $section, 'fields' => $invalid), true);
    $t->equals(400, $error['status'], 'invalid patch rejected: ' . key($invalid));
}
newsletter_rpc('nl_add_block', $write + array('type' => 'image', 'fields' => array('image_url' => 'https://example.test/a.png')), true);
newsletter_rpc('nl_reorder_blocks', $write + array('block_ids' => array($heading, $heading, $text)), true);
newsletter_rpc('nl_reorder_blocks', $write + array('block_ids' => array($heading)), true);
$order = array($text, $section, $heading);
$result = newsletter_rpc('nl_reorder_blocks', $write + array('block_ids' => $order));
$t->equals($order, array_column(newsletter_rpc('nl_get_newsletter', $id)['blocks'], 'block_id'), 'reorder survives reload');
$write = $id + array('revision' => $result['revision'], 'block_id' => $text);
newsletter_rpc('nl_remove_block', $write, true);
$result = newsletter_rpc('nl_remove_block', $write + array('confirm' => true));
$result = newsletter_rpc('nl_update_meta', $id + array('revision' => $result['revision'], 'subject' => 'New subject', 'preheader' => 'Sneak peek'));
$draft = newsletter_rpc('nl_get_newsletter', $id);
$t->equals(array($section, $heading), array_column($draft['blocks'], 'block_id'), 'remove only confirmed block');
$t->equals('Sneak peek', $draft['preheader'], 'hidden preheader stored separately from body blocks');
$t->equals('New subject', $draft['subject'], 'subject persisted');
$preview = newsletter_rpc('nl_preview', $id);
$t->equals($draft['rendered_html'], $preview['rendered_html'], 'preview uses saved HTML');
$t->check(strpos($preview['rendered_html'], '{{unsubscribe_url}}') !== false && strpos($preview['rendered_html'], '.blue{color:blue}') !== false,
    'markup retains template footer and CSS');
$t->equals('["staff"]', $wpdb->get_var('SELECT recipient_lists FROM wp_azure_newsletters'), 'recipient lists untouched');
$t->equals(0, $wpdb->get_var('SELECT COUNT(*) FROM wp_azure_newsletter_queue'), 'no queue activity');
$t->check(strpos($wpdb->get_var("SELECT args_summary FROM wp_azure_ai_audit WHERE tool='nl_add_block' AND status='ok'"), $section) !== false,
    'audit contains new ID');
$write = $id + array('revision' => $result['revision']);
$writes = array(
    'nl_update_meta' => array('subject' => 'No'),
    'nl_upload_image' => array('url' => 'https://example.test/test.png', 'filename' => 'test.png', 'alt' => 'Picture'),
    'nl_remove_block' => array('confirm' => true, 'block_id' => $section),
    'nl_reorder_blocks' => array('block_ids' => array($heading, $section)),
    'nl_add_block' => array('type' => 'spacer', 'fields' => array()),
    'nl_update_block' => array('block_id' => $heading, 'fields' => array('title' => 'No')),
);
foreach (array('scheduled', 'sent') as $status) {
    $wpdb->update('wp_azure_newsletters', array('status' => $status), $id);
    foreach ($writes as $name => $args) {
        $t->equals('newsletter_not_draft', newsletter_rpc($name, $write + $args, true)['code'], "$name blocked for $status");
    }
}
$t->equals(array(), WP_Shim::$http_calls, 'no external requests');
newsletter_fixture('{"pages":[]}', $html);
$t->equals(400, newsletter_rpc('nl_get_newsletter', $id, true)['status'], 'do not silently replace unsupported projects with HTML');
newsletter_fixture('{"pages":[{"frames":[{"component":{"type":"wrapper","components":[]}}]}]}', $html);
$draft = newsletter_rpc('nl_get_newsletter', $id);
$error = newsletter_rpc('nl_add_block', $id + array('revision' => $draft['revision'], 'type' => 'heading', 'fields' => array('title' => 'New')), true);
$t->equals(400, $error['status'], 'an empty source must not overwrite a nonempty email');
$t->equals($html, newsletter_rpc('nl_preview', $id)['rendered_html'], 'mismatched email preserved');
newsletter_fixture('', '<table class="nl-stack-cols"><tr><td width="50%"><p>Left</p></td><td width="50%"><p>Right</p></td></tr></table>');
$draft = newsletter_rpc('nl_get_newsletter', $id);
$columns = $draft['blocks'][0]['children'];
$t->equals(2, count($columns), 'repeated fields in separate cells get individual block IDs');
newsletter_rpc('nl_update_block', $id + array('revision' => $draft['revision'], 'block_id' => $columns[1]['block_id'], 'fields' => array('what_html' => 'Changed')));
$columns = newsletter_rpc('nl_get_newsletter', $id)['blocks'][0]['children'];
$t->equals(array('Left', 'Changed'), array_column(array_column($columns, 'fields'), 'what_html'), 'edit only the selected nested paragraph');
exit($t->finish() ? 1 : 0);
