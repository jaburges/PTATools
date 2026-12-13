<?php
/** GrapesJS component/HTML boundary for the draft editor. No shortcode expansion. */
if (!defined('ABSPATH')) { exit; }

final class Azure_Newsletter_Draft_Markup {
    // GrapesJS omits tagName when it is the default for the component type.
    private const TAGS = array(
        'wrapper' => 'body', 'table' => 'table', 'tbody' => 'tbody', 'thead' => 'thead',
        'tfoot' => 'tfoot', 'row' => 'tr', 'cell' => 'td', 'link' => 'a', 'image' => 'img',
        'email-image' => 'img', 'email-button' => 'table', 'email-spacer' => 'table',
        'nl-section' => 'table', 'nl-section-body' => 'td', 'nl-columns' => 'table',
        'nl-column' => 'td', 'nl-now-next' => 'table', 'pta-directory' => 'table',
        'pta-open-positions' => 'table', 'latest-posts' => 'table', 'wp-shortcode' => 'table',
        'html-block' => 'table', 'text' => 'div', 'default' => 'div',
    );

    public static function tag($node) {
        $type = $node->type ?? 'default';
        return strtolower($node->tagName ?? self::TAGS[$type] ?? $type);
    }

    public static function classes($node) {
        $classes = preg_split('/\s+/', trim($node->attributes->class ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($node->classes ?? array() as $class) {
            $classes[] = is_string($class) ? $class : ($class->name ?? '');
        }
        return array_unique($classes);
    }

    public static function chrome($node) {
        $chrome = array('nl-row-gap', 'nl-section-handle', 'nl-section-hint');
        return in_array($node->type ?? '', $chrome, true) || (bool) array_intersect(self::classes($node), $chrome);
    }

    public static function children($node) {
        $html = '';
        foreach ($node->components ?? array() as $child) {
            $html .= self::render($child);
        }
        return $html;
    }

    public static function render($node) {
        if (self::chrome($node)) {
            return '';
        }
        $tag = self::tag($node);
        if ($tag === 'textnode') {
            return htmlspecialchars($node->content ?? '', ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        if ($tag === 'comment') {
            return '<!--' . ($node->content ?? '') . '-->';
        }
        if (!preg_match('/^[a-z][a-z0-9-]*$/D', $tag) || in_array($tag, array('script', 'iframe', 'object', 'embed'), true)) {
            throw new InvalidArgumentException('Unsupported component in draft. Open and save it in the designer first.');
        }
        $attrs = (array) ($node->attributes ?? array());
        if ($tag === 'details') {
            unset($attrs['open']); // FAQ is open for editing only, as in getEmailReadyHtml().
        }
        $classes = self::classes($node);
        if ($classes) {
            $attrs['class'] = implode(' ', $classes);
        }
        if (!empty((array) ($node->style ?? array()))) {
            $attrs['style'] = '';
            foreach ($node->style as $name => $value) {
                $attrs['style'] .= $name . ':' . $value . ';';
            }
        }
        if ($tag === 'img' && !empty($node->src)) {
            $attrs['src'] = $node->src;
        }
        $html = '<' . $tag;
        foreach ($attrs as $key => $value) {
            if (is_scalar($value) && preg_match('/^[a-z_:][a-z0-9_:.-]*$/iD', $key)
                && !preg_match('/^(on|data-gjs-|contenteditable)/i', $key)) {
                $html .= ' ' . $key . '="' . esc_attr($value) . '"';
            }
        }
        if (in_array($tag, array('img', 'br', 'hr', 'wbr', 'source', 'col', 'input'), true)) {
            return $html . '/>';
        }
        // Settings caches a copy of innerHTML in content. Like getHtml(),
        // always prefer real components if both are present.
        $inside = !empty($node->components) ? self::children($node) : ($node->content ?? '');
        return $html . '>' . $inside . '</' . $tag . '>';
    }

    public static function text($node) {
        return trim(html_entity_decode(strip_tags(self::render($node)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function plain($value) {
        if (!is_string($value) || strlen($value) > 2000) {
            throw new InvalidArgumentException('Expected a short text field.');
        }
        self::literal($value);
        $clean = sanitize_text_field($value);
        self::literal($clean);
        return $clean;
    }

    // New content must not introduce shortcodes or personalization directives
    // into a later human-initiated send, even via an encoded bracket.
    private static function literal($value) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/\[|\{\{|%7b%7b|<\?/i', $decoded)) {
            throw new InvalidArgumentException('Use literal newsletter copy, not shortcodes or template tokens.');
        }
    }

    public static function url($value, $allow_mail = true) {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20<>"\\\\]/', $value)) {
            throw new InvalidArgumentException('Invalid URL.');
        }
        self::literal($value);
        if ($allow_mail && preg_match('/^mailto:([^?]+)/i', $value, $mail) && is_email($mail[1])) {
            return esc_url_raw($value, array('mailto'));
        }
        if (!preg_match('~^https?://~i', $value) || !filter_var($value, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Use an absolute HTTP(S) URL or a mailto: link for buttons.');
        }
        return esc_url_raw($value, array('http', 'https'));
    }

    public static function rich_text($value, $inline = false) {
        if (!is_string($value) || strlen($value) > 50000) {
            throw new InvalidArgumentException('what_html must be a string up to 50000 bytes.');
        }
        self::literal($value);
        $allowed = array_fill_keys(array('br', 'b', 'strong', 'i', 'em', 'u', 's', 'span', 'sup', 'sub'), array());
        $allowed['a'] = array('href' => true, 'title' => true);
        if (!$inline) {
            $allowed += array_fill_keys(array('div', 'p', 'ul', 'ol', 'li', 'blockquote'), array());
        } elseif (preg_match('~<(?:div|p|ul|ol|li|blockquote)\b~i', $value)) {
            throw new InvalidArgumentException('This is a paragraph. Use inline formatting and <br> for line breaks.');
        }
        $html = wp_kses(wp_kses_post($value), $allowed, array('http', 'https', 'mailto'));
        self::literal(strip_tags($html));
        return self::parse($html, true);
    }

    /** Parse HTML-only legacy drafts, new block templates or already allowlisted rich text. */
    public static function parse($html, $rich = false) {
        if ($html === '') {
            return array();
        }
        if (!class_exists('DOMDocument')) {
            throw new InvalidArgumentException('Newsletter markup editing requires the PHP DOM extension.');
        }
        $dom = new DOMDocument();
        $ok = $dom->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$ok || !$body) {
            throw new InvalidArgumentException('Could not parse newsletter HTML.');
        }
        return self::from_dom($body, $rich);
    }

    private static function from_dom($parent, $rich) {
        $nodes = array();
        foreach ($parent->childNodes as $el) {
            if ($el instanceof DOMText || $el instanceof DOMComment) {
                if ($rich && $el instanceof DOMComment) {
                    continue;
                }
                $nodes[] = (object) array('type' => $el instanceof DOMText ? 'textnode' : 'comment', 'content' => $el->nodeValue);
                continue;
            }
            if (!($el instanceof DOMElement)) {
                continue;
            }
            $tag = $el->tagName;
            $node = (object) array('tagName' => $tag, 'attributes' => new stdClass());
            foreach ($el->attributes as $attr) {
                if ($attr->name === 'class') {
                    $node->classes = preg_split('/\s+/', trim($attr->value));
                } elseif ($attr->name === 'style') {
                    $node->style = new stdClass();
                    foreach (explode(';', $attr->value) as $decl) {
                        if (strpos($decl, ':') !== false) {
                            list($k, $v) = explode(':', $decl, 2);
                            $node->style->{trim($k)} = trim($v);
                        }
                    }
                } else {
                    $node->attributes->{$attr->name} = $rich && $attr->name === 'href' ? self::url($attr->value) : $attr->value;
                }
            }
            $types = array('td' => 'cell', 'tr' => 'row', 'table' => 'table', 'tbody' => 'tbody', 'a' => 'link', 'img' => 'image');
            $node->type = $types[$tag] ?? 'text';
            $custom = array('nl-section' => 'nl-section', 'nl-section-body' => 'nl-section-body',
                'nl-stack-cols' => 'nl-columns', 'nl-column' => 'nl-column', 'nl-button' => 'email-button');
            foreach ($node->classes ?? array() as $class) {
                if (isset($custom[$class])) {
                    $node->type = $custom[$class];
                }
            }
            if ($tag === 'br' || $tag === 'hr') {
                $node->type = 'default';
                $node->void = true;
            }
            if ($el->hasChildNodes()) {
                $node->components = self::from_dom($el, $rich);
            }
            $nodes[] = $node;
        }
        return $nodes;
    }
}
