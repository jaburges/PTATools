<?php
/** One saved campaign, not a template. Work on an isolated copy until commit. */
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-draft-blocks.php';
require_once __DIR__ . '/class-newsletter-email-css.php';

final class Azure_Newsletter_Draft_Project {
    private $project;
    private $root;
    private $html;
    private $source_matches;
    private $preheader;
    private $containers = array();
    private $index = array();
    private $blocks = array();

    public function __construct(array $row) {
        $this->html = (string) $row['content_html'];
        $body = preg_match('~<body\b[^>]*>(.*)</body>~is', $this->html, $match) ? $match[1] : $this->html;
        $json = trim((string) $row['content_json']);
        if (in_array($json, array('', '{}', '[]', 'null'), true)) {
            // The designer itself falls back to initialHtml only for these rows.
            $this->root = (object) array('type' => 'wrapper', 'components' => Azure_Newsletter_Draft_Markup::parse($body));
        } else {
            // Keep objects intact: e.g. an empty style map must not turn into [].
            $this->project = json_decode($json);
            $pages = $this->project->pages ?? null;
            $frames = $pages[0]->frames ?? null;
            $this->root = $frames[0]->component ?? null;
            if (!is_array($pages) || count($pages) !== 1 || !is_array($frames) || count($frames) !== 1
                || !is_object($this->root) || ($this->root->type ?? '') !== 'wrapper') {
                throw new InvalidArgumentException('Unsupported designer project. Open and save it in the newsletter designer before editing.');
            }
        }
        $this->root->components = $this->root->components ?? array();
        $canvas = null;
        $this->validate($this->root, $canvas);
        // Do not silently discard copy if a legacy import or manual HTML edit
        // left the designer project out of sync. Compare before any mutations.
        $this->source_matches = self::content_signature($body)
            === self::content_signature(Azure_Newsletter_Draft_Markup::children($this->root));
        if ($canvas) {
            // Like findEmailCanvasCell(), keep the unsubscribe/footer row out
            // of the editing surface. Older templates have several body rows.
            foreach ($this->cells($canvas) as $cell) {
                if (preg_match('/\{\{(?:unsubscribe_url|view_in_browser_url)\}\}/i', Azure_Newsletter_Draft_Markup::render($cell))) {
                    continue;
                }
                $this->containers[] = $cell;
            }
            if (!$this->containers) {
                throw new InvalidArgumentException('No editable newsletter body cell found.');
            }
        } else {
            $this->containers[] = $this->root;
        }
        $this->refresh();
    }

    private static function content_signature($body) {
        $text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return array(
            preg_replace('/\s+/u', '', $text),
            preg_match_all('/<img\b/i', $body),
            substr_count($body, '{{unsubscribe_url}}'),
            substr_count($body, '{{view_in_browser_url}}'),
        );
    }

    private function validate($node, &$canvas, $depth = 0) {
        if (!is_object($node) || $depth > 80 || !is_array($node->components ?? array())) {
            throw new InvalidArgumentException('Unsupported designer component tree.');
        }
        $m = Azure_Newsletter_Draft_Markup::class;
        if (!$canvas && $m::tag($node) === 'table'
            && (in_array((string) ($node->attributes->width ?? ''), array('600', '600px'), true)
                || ($node->style->{'max-width'} ?? '') === '600px' || ($node->style->width ?? '') === '600px')) {
            $canvas = $node;
        }
        if (in_array('nl-preheader', $m::classes($node), true)) {
            $this->preheader = $node;
        }
        foreach ($node->components ?? array() as $child) {
            $this->validate($child, $canvas, $depth + 1);
        }
    }

    private function cells($table) {
        $cells = array();
        foreach ($table->components ?? array() as $child) {
            $tag = Azure_Newsletter_Draft_Markup::tag($child);
            if (in_array($tag, array('tbody', 'thead', 'tfoot', 'tr'), true)) {
                $cells = array_merge($cells, $this->cells($child));
            } elseif ($tag === 'td' || $tag === 'th') {
                $cells[] = $child;
            }
        }
        return $cells;
    }

    public function blocks() {
        return $this->blocks;
    }

    public function preheader() {
        return $this->preheader ? Azure_Newsletter_Draft_Markup::text($this->preheader) : '';
    }

    public function set_preheader($value) {
        $text = Azure_Newsletter_Draft_Markup::plain($value);
        if (!$this->preheader) {
            $this->preheader = Azure_Newsletter_Draft_Markup::parse(
                '<div class="nl-preheader" style="display:none;max-height:0;overflow:hidden;mso-hide:all"></div>'
            )[0];
            $first = $this->containers[0];
            $first->components = $first->components ?? array();
            array_unshift($first->components, $this->preheader);
        }
        unset($this->preheader->content);
        $this->preheader->components = array((object) array('type' => 'textnode', 'content' => $text));
    }

    private function refresh() {
        $this->index = $this->blocks = array();
        foreach ($this->containers as $i => $parent) {
            $this->blocks = array_merge($this->blocks, $this->list_children($parent, 'body-' . $i));
        }
    }

    private function visible($node) {
        $m = Azure_Newsletter_Draft_Markup::class;
        return !$m::chrome($node) && $node !== $this->preheader && $m::tag($node) !== 'comment'
            && !($m::tag($node) === 'textnode' && trim(str_replace("\xc2\xa0", ' ', $node->content ?? '')) === '');
    }

    // IDs are deterministic before the first write. Persist them on actual
    // components so changing text or order does not change a caller's handles.
    private function identify($node, $path) {
        $id = $node->ptaBlockId ?? $node->attributes->{'data-nl-id'} ?? '';
        if (!is_string($id) || !preg_match('/^b_[0-9a-f]{20}$/D', $id) || isset($this->index[$id])) {
            $id = 'b_' . substr(hash('sha256', $path . ':' . Azure_Newsletter_Draft_Markup::tag($node)), 0, 20);
            while (isset($this->index[$id])) {
                $id = 'b_' . substr(hash('sha256', $id), 0, 20);
            }
        }
        if ($this->project) {
            $node->ptaBlockId = $id;
        } elseif (Azure_Newsletter_Draft_Markup::tag($node) !== 'textnode') {
            $node->attributes->{'data-nl-id'} = $id;
        }
        return $id;
    }

    private function list_children($parent, $group) {
        $result = array();
        $m = Azure_Newsletter_Draft_Markup::class;
        foreach ($parent->components ?? array() as $i => $node) {
            if (!$this->visible($node) || preg_match('/\{\{(?:unsubscribe_url|view_in_browser_url)\}\}/i', $m::render($node))) {
                continue;
            }
            $id = $this->identify($node, $group . '/' . $i);
            list($type, $fields) = Azure_Newsletter_Draft_Blocks::inspect($node);
            $block = array('block_id' => $id, 'group' => $group, 'type' => $type, 'fields' => (object) $fields);
            $this->index[$id] = array($node, $parent, $i, $group);
            // Repeated headings, text blocks and calls to action are individually
            // addressable, without guessing which one a section patch meant.
            if ($m::tag($node) === 'table' && !in_array($type, array('button', 'spacer', 'divider'), true)) {
                $children = array();
                $cells = $this->cells($node);
                foreach ($cells as $j => $cell) {
                    $parts = array_filter($cell->components ?? array(), array($this, 'visible'));
                    if (count($parts) > 1 || ($parts && (count($cells) > 1 || $m::tag(reset($parts)) === 'table'))) {
                        $children = array_merge($children, $this->list_children($cell, $id . '/cell-' . $j));
                    }
                }
                if ($children) {
                    $block['children'] = $children;
                }
            }
            $result[] = $block;
        }
        return $result;
    }

    private function locate($id) {
        if (!isset($this->index[$id])) {
            throw new InvalidArgumentException('Unknown block ID. Read the latest draft before editing.');
        }
        return $this->index[$id];
    }

    public function change($tool, array $args) {
        $id = $args['block_id'] ?? null;
        switch ($tool) {
            case 'nl_update_block':
                list($node) = $this->locate($id);
                Azure_Newsletter_Draft_Blocks::patch($node, (array) $args['fields']);
                break;
            case 'nl_add_block':
                if (isset($args['after_block_id'])) {
                    list(, $parent, $offset) = $this->locate($args['after_block_id']);
                    $offset++;
                } else {
                    $parent = end($this->containers);
                    $offset = count($parent->components ?? array());
                }
                $node = Azure_Newsletter_Draft_Blocks::create($args['type'], (array) $args['fields']);
                $id = $this->identify($node, bin2hex(random_bytes(16)));
                $parent->components = $parent->components ?? array();
                array_splice($parent->components, $offset, 0, array($node));
                break;
            case 'nl_remove_block':
                list(, $parent, $offset) = $this->locate($id);
                array_splice($parent->components, $offset, 1);
                unset($parent->content);
                return array('removed_block_id' => $id);
            case 'nl_reorder_blocks':
                $ids = $args['block_ids'];
                if (!$ids || count(array_unique($ids)) !== count($ids)) {
                    throw new InvalidArgumentException('Provide a nonempty list of unique block IDs.');
                }
                list(, $parent, , $group) = $this->locate($ids[0]);
                $positions = array();
                foreach ($this->index as $entry) {
                    if ($entry[3] === $group) {
                        $positions[] = $entry[2];
                    }
                }
                if (count($ids) !== count($positions)) {
                    throw new InvalidArgumentException('Include every block in exactly one sibling group.');
                }
                foreach ($ids as $i => $next) {
                    list($node, $container) = $this->locate($next);
                    if ($container !== $parent) {
                        throw new InvalidArgumentException('Blocks must share the same group.');
                    }
                    $parent->components[$positions[$i]] = $node;
                }
                return array('block_ids' => $ids);
            default:
                throw new InvalidArgumentException('Unknown block operation.');
        }
        $this->refresh();
        list($node, , , $group) = $this->locate($id);
        list($type, $fields) = Azure_Newsletter_Draft_Blocks::inspect($node);
        return array('block' => array('block_id' => $id, 'type' => $type, 'group' => $group, 'fields' => (object) $fields));
    }

    // GrapesJS stores editable inner HTML in addition to components after a
    // selection. Don't let a stale trait reintroduce a removed or edited block.
    private function clear_cached_html($node) {
        if (!empty($node->components)) {
            unset($node->content);
            foreach ($node->components as $child) {
                $this->clear_cached_html($child);
            }
        }
    }

    public function changes() {
        if (!$this->source_matches) {
            throw new InvalidArgumentException('Designer source and saved email differ. Review and save in the designer before editing blocks.');
        }
        $this->clear_cached_html($this->root);
        $body = Azure_Newsletter_Email_Css::wrap_image_hrefs(Azure_Newsletter_Draft_Markup::children($this->root));
        // Existing CSS (including GrapesJS-generated classes and mobile rules)
        // remains verbatim. New components use inline styles and designer classes.
        $html = $this->html;
        if (preg_match('~<body\b[^>]*>~i', $html, $open, PREG_OFFSET_CAPTURE)) {
            $end = strripos($html, '</body>');
            if ($end === false) {
                throw new InvalidArgumentException('Incomplete email document. Re-save in the designer first.');
            }
            $html = substr($html, 0, $open[0][1] + strlen($open[0][0])) . $body . substr($html, $end);
        } else {
            $html = '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>'
                . $body . '</body></html>';
        }
        if (stripos($html, 'pta-nl-stack-cols') === false && stripos($html, '</head>') !== false) {
            $css = Azure_Newsletter_Email_Css::class;
            $styles = '<style>/* pta-nl-stack-cols */' . $css::column_gap_css() . $css::divider_css()
                . $css::column_stack_css() . $css::fluid_wrapper_css() . '</style>';
            $html = substr_replace($html, $styles, stripos($html, '</head>'), 0);
        }
        $changes = array('content_html' => $html, 'content_json' => '');
        if ($this->project) {
            $changes['content_json'] = wp_json_encode($this->project);
            if (!$changes['content_json']) {
                throw new InvalidArgumentException('Could not serialize designer project.');
            }
        }
        return $changes;
    }
}
