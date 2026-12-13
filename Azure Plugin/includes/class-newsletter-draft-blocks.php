<?php
/** Editable fields correspond to actual components, never user-supplied selectors. */
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-draft-markup.php';

final class Azure_Newsletter_Draft_Blocks {
    const TYPES = array(
        'heading' => array('title'),
        'text' => array('what_html'),
        'button' => array('button_label', 'button_url'),
        'image' => array('image_id', 'image_url', 'alt'),
        'section' => array('title', 'when', 'where', 'what_html', 'button_label', 'button_url', 'image_id', 'image_url', 'alt', 'layout_side'),
        'divider' => array(),
        'spacer' => array(),
    );

    private const TABLE = '<table width="100%" cellpadding="0" cellspacing="0" border="0"><tbody><tr>';
    private const END = '</tr></tbody></table>';
    private const TITLE = '<h1 style="margin:0 0 12px;font-family:Arial,sans-serif;font-size:28px"></h1>';
    private const BODY = '<div data-nl-field="what_html" style="font-family:Arial,sans-serif;font-size:14px;line-height:22px"></div>';
    private const IMAGE = '<img width="100%" style="display:block;width:100%;max-width:100%;height:auto">';
    private const BUTTON = '<table class="nl-button" align="center" cellpadding="0" cellspacing="0" border="0"><tbody><tr>'
        . '<td bgcolor="#2271b1" align="center"><a target="_blank" style="display:inline-block;padding:14px 30px;color:#ffffff;text-decoration:none;font-weight:bold"></a></td>'
        . self::END;

    /** Create only known designer markup. No supplied content is interpolated into it. */
    public static function create($type, array $fields) {
        if (!isset(self::TYPES[$type]) || array_diff(array_keys($fields), self::TYPES[$type])) {
            throw new InvalidArgumentException('Unknown type or fields. See nl_list_block_types.');
        }
        $has_image = isset($fields['image_id']) || isset($fields['image_url']);
        $has_button = isset($fields['button_label']) || isset($fields['button_url']);
        if (($type === 'heading' || $type === 'section') && !isset($fields['title'])) {
            throw new InvalidArgumentException('A title is required.');
        }
        if ($type === 'text' && !isset($fields['what_html'])) {
            throw new InvalidArgumentException('Text requires what_html.');
        }
        if (($type === 'button' || $has_button) && !isset($fields['button_label'], $fields['button_url'])) {
            throw new InvalidArgumentException('Provide both button_label and button_url.');
        }
        if ($type === 'image' && !$has_image) {
            throw new InvalidArgumentException('Provide image_id or image_url.');
        }
        switch ($type) {
            case 'section':
                $copy = '<div data-nl-field="when"></div><div data-nl-field="where"></div>' . self::BODY;
                if ($has_image) {
                    $cell = '<td class="nl-stack-col nl-column" width="50%" valign="top" style="padding:10px;width:50%">';
                    $copy = '<table class="nl-stack-cols" width="100%" cellpadding="0" cellspacing="0" border="0"><tbody><tr>'
                        . $cell . self::IMAGE . '</td>' . $cell . $copy . '</td>' . self::END;
                }
                $html = '<table class="nl-section" width="100%" cellpadding="0" cellspacing="0" border="0"><tbody><tr>'
                    . '<td class="nl-section-body" valign="top">' . self::TITLE . $copy
                    . ($has_button ? self::BUTTON : '') . '</td>' . self::END;
                break;
            case 'button':
                $html = self::BUTTON;
                break;
            case 'spacer':
                $html = self::TABLE . '<td style="height:30px;line-height:30px;font-size:1px">&nbsp;</td>' . self::END;
                break;
            case 'divider':
                $html = '<table class="nl-divider" width="100%" cellpadding="0" cellspacing="0" border="0"><tbody><tr>'
                    . '<td class="nl-divider-rule" height="2" bgcolor="#dddddd">&nbsp;</td>' . self::END;
                break;
            default:
                $content = array('heading' => self::TITLE, 'text' => self::BODY, 'image' => self::IMAGE);
                $html = self::TABLE . '<td>' . $content[$type] . '</td>' . self::END;
        }
        $node = Azure_Newsletter_Draft_Markup::parse($html)[0];
        if ($fields) {
            self::patch($node, $fields);
        }
        return $node;
    }

    /** Identify leaf components once, keeping object references for patches. */
    private static function collect($node, &$slots, $button = null, $row = null, $cell = null) {
        $m = Azure_Newsletter_Draft_Markup::class;
        if ($m::chrome($node)) {
            return;
        }
        $tag = $m::tag($node);
        $classes = $m::classes($node);
        $field = $node->attributes->{'data-nl-field'} ?? '';
        if (in_array($field, array('when', 'where', 'what_html'), true)) {
            $slots[$field][] = $node;
            return;
        }
        if ($tag === 'table' && (($node->type ?? '') === 'email-button' || in_array('nl-button', $classes, true))) {
            $button = $node;
        }
        if ($tag === 'tr') {
            $row = $node;
        }
        if ($tag === 'td' && (($node->type ?? '') === 'nl-column' || in_array('nl-column', $classes, true)
            || ($node->attributes->width ?? '') === '50%')) {
            $cell = $node;
            $slots['rows'][] = array($row, $cell);
        }
        if ($tag === 'img') {
            $slots['image'][] = $node;
            $slots['image_cell'][] = $cell;
        } elseif ($tag === 'a' && $button) {
            $slots['button'][] = $node;
            $slots['button_table'][] = $button;
        } elseif (preg_match('/^h[1-6]$/', $tag)) {
            $slots['title'][] = $node;
        } elseif (!$button && in_array($tag, array('p', 'div', 'blockquote', 'ul', 'ol', 'td'), true)
            && self::inline_body($node)) {
            $slots['what_html'][] = $node;
        } else {
            foreach ($node->components ?? array() as $child) {
                self::collect($child, $slots, $button, $row, $cell);
            }
        }
    }

    private static function inline_body($node) {
        foreach ($node->components ?? array() as $child) {
            if (!in_array(Azure_Newsletter_Draft_Markup::tag($child),
                array('textnode', 'br', 'span', 'strong', 'em', 'b', 'i', 'u', 'a', 's', 'sup', 'sub', 'font', 'li'), true)) {
                return false;
            }
        }
        $html = Azure_Newsletter_Draft_Markup::render($node);
        return !preg_match('/<(?:img|table)\b|\[[a-z]|\{\{(?:unsubscribe|view_in_browser)/i', $html)
            && trim(str_replace("\xc2\xa0", ' ', Azure_Newsletter_Draft_Markup::text($node))) !== '';
    }

    public static function inspect($node) {
        $slots = array();
        self::collect($node, $slots);
        $fields = array();
        $m = Azure_Newsletter_Draft_Markup::class;
        foreach (array('title', 'when', 'where', 'what_html') as $key) {
            if (count($slots[$key] ?? array()) === 1) {
                $target = $slots[$key][0];
                $fields[$key] = $key === 'what_html'
                    ? (!empty($target->components) ? $m::children($target) : ($target->content ?? ''))
                    : $m::text($target);
            }
        }
        if (count($slots['button'] ?? array()) === 1) {
            $link = $slots['button'][0];
            $fields['button_label'] = $m::text($link);
            $fields['button_url'] = $link->attributes->href ?? '';
        }
        if (count($slots['image'] ?? array()) === 1) {
            $img = $slots['image'][0];
            $fields['image_id'] = (int) ($img->attributes->{'data-attachment-id'} ?? 0) ?: null;
            $fields['image_url'] = $img->src ?? $img->attributes->src ?? '';
            $fields['alt'] = $img->attributes->alt ?? '';
            $rows = $slots['rows'] ?? array();
            if (count($rows) === 2 && $rows[0][0] && $rows[0][0] === $rows[1][0]
                && in_array($slots['image_cell'][0], array($rows[0][1], $rows[1][1]), true)) {
                $fields['layout_side'] = $slots['image_cell'][0] === $rows[0][1] ? 'left' : 'right';
            }
        }
        $classes = $m::classes($node);
        $type = 'group';
        if (in_array('nl-section', $classes, true) || ($node->type ?? '') === 'nl-section') {
            $type = 'section';
        } elseif (in_array('nl-stack-cols', $classes, true) || ($node->type ?? '') === 'nl-columns') {
            $type = 'columns';
        } elseif (in_array('nl-divider', $classes, true) || $m::tag($node) === 'hr') {
            $type = 'divider';
        } elseif (isset($fields['title'])) {
            $type = count($fields) === 1 ? 'heading' : 'section';
        } elseif (isset($fields['button_label']) && $slots['button_table'][0] === $node) {
            $type = 'button';
        } elseif (isset($fields['button_label']) || (isset($fields['image_url']) && isset($fields['what_html']))) {
            $type = 'group';
        } elseif (isset($fields['image_url'])) {
            $type = 'image';
        } elseif (isset($fields['what_html'])) {
            $type = 'text';
        } elseif (trim(str_replace("\xc2\xa0", ' ', $m::text($node))) === '' && empty($slots['image'])) {
            $type = 'spacer';
        }
        return array($type, $fields, $slots);
    }

    public static function patch($node, array $changes) {
        list(, $fields, $slots) = self::inspect($node);
        if (!$changes || array_diff_key($changes, $fields)) {
            throw new InvalidArgumentException('Patch only fields returned for this block. For repeated fields use the child block ID.');
        }
        $m = Azure_Newsletter_Draft_Markup::class;
        foreach ($changes as $name => $value) {
            if ($name === 'what_html') {
                $target = $slots[$name][0];
                $target->components = $m::rich_text($value, $m::tag($target) === 'p');
                unset($target->content);
            } elseif (in_array($name, array('title', 'when', 'where', 'button_label'), true)) {
                $value = $m::plain($value);
                if ($value === '' && in_array($name, array('title', 'button_label'), true)) {
                    throw new InvalidArgumentException('Title and button label cannot be empty.');
                }
                $target = $slots[$name === 'button_label' ? 'button' : $name][0];
                $target->components = array((object) array('type' => 'textnode', 'content' => $value));
                unset($target->content);
                if ($name === 'button_label') {
                    $slots['button_table'][0]->button_text = $value;
                }
            } elseif ($name === 'button_url') {
                $link = $slots['button'][0];
                $link->attributes = $link->attributes ?? new stdClass();
                $link->attributes->href = $slots['button_table'][0]->button_url = $m::url($value);
            } elseif ($name === 'layout_side') {
                if (!in_array($value, array('left', 'right'), true)) {
                    throw new InvalidArgumentException('layout_side must be left or right.');
                }
                if ($value !== $fields[$name]) {
                    $row = $slots['rows'][0][0];
                    $a = array_search($slots['rows'][0][1], $row->components, true);
                    $b = array_search($slots['rows'][1][1], $row->components, true);
                    $row->components[$a] = $slots['rows'][1][1];
                    $row->components[$b] = $slots['rows'][0][1];
                }
            }
        }
        if (array_intersect(array_keys($changes), array('image_id', 'image_url', 'alt'))) {
            $img = $slots['image'][0];
            $img->attributes = $img->attributes ?? new stdClass();
            if (array_key_exists('image_id', $changes) && array_key_exists('image_url', $changes)) {
                throw new InvalidArgumentException('Specify only one of image_id and image_url.');
            }
            $alt = $m::plain(array_key_exists('alt', $changes) ? $changes['alt'] : $fields['alt']);
            if ($alt === '') {
                throw new InvalidArgumentException('An image needs descriptive alt text.');
            }
            $img->attributes->alt = $alt;
            if (array_key_exists('image_id', $changes)) {
                $id = $changes['image_id'];
                if (!is_int($id) || $id < 1 || !wp_attachment_is_image($id) || !($url = wp_get_attachment_url($id))) {
                    throw new InvalidArgumentException('Select a valid Media Library image.');
                }
                $img->attributes->{'data-attachment-id'} = (string) $id;
                $img->attributes->src = $m::url($url, false);
            } elseif (array_key_exists('image_url', $changes)) {
                unset($img->attributes->{'data-attachment-id'});
                $img->attributes->src = $m::url($changes['image_url'], false);
            }
            if (isset($changes['image_id']) || isset($changes['image_url'])) {
                $img->src = $img->attributes->src;
                unset($img->attributes->srcset, $img->attributes->sizes);
            }
        }
    }
}
