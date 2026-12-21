<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Turns a campaign's blocks into one email: table layout and inline styles so every mail app
 * shows it, plus a dark-mode style sheet for apps that support it. $mode is "auto" (the real
 * email: follows each person's phone), or "light" / "dark" (the admin preview, forced).
 */
class MailRenderer
{
    /** role => [css property, light, dark] */
    private const ROLES = [
        'page' => ['background-color', '#f3f4f4', '#000000'],
        'card' => ['background-color', '#ffffff', '#0d0d0d'],
        'tx' => ['color', '#0a0a0a', '#f2f2f2'],
        'sb' => ['color', '#4d4d4d', '#a3a3a3'],
        'mu' => ['color', '#767676', '#8a8a8a'],
        'ln' => ['border-color', '#ececec', '#1f1f1f'],
        'bdc' => ['border-color', '#e4e6e6', '#1f1f1f'],
        'ft' => ['background-color', '#fafafa', '#080808'],
        'btn' => ['background-color', '#054f31', '#22d3a0'],
        'btx' => ['color', '#ffffff', '#04130d'],
        'tagbg' => ['background-color', '#e7f0eb', '#0d0d0d'],
        'tagtx' => ['color', '#054f31', '#22d3a0'],
        'tagbd' => ['border-color', '#e7f0eb', '#1d5c47'],
        'nb' => ['background-color', '#0a0a0a', '#1a1a1a'],
        'nx' => ['color', '#ffffff', '#22d3a0'],
        'pn' => ['background-color', '#f6f7f7', '#141414'],
        'cv' => ['background-color', '#054f31', '#22d3a0'],
        'cvx' => ['color', '#ffffff', '#04130d'],
        'acc' => ['color', '#054f31', '#22d3a0'],
    ];

    private string $mode = 'auto';

    private string $first = 'there';

    private string $unsubscribe = '#';

    /**
     * @param  array{subject: string, preheader?: ?string, options?: ?array, blocks?: ?array}  $campaign
     * @param  array{first_name?: string, unsubscribe_url?: string, mode?: string}  $for
     */
    public function render(array $campaign, array $for = []): string
    {
        $mode = $for['mode'] ?? 'auto';
        $this->mode = in_array($mode, ['auto', 'light', 'dark'], true) ? $mode : 'auto';
        $this->first = trim((string) ($for['first_name'] ?? '')) ?: 'there';
        $this->unsubscribe = (string) ($for['unsubscribe_url'] ?? '#');

        $subject = $this->mergeRaw((string) ($campaign['subject'] ?? ''));
        $pre = $this->mergeRaw((string) ($campaign['preheader'] ?? ''));
        $showHeader = (bool) ($campaign['options']['header'] ?? true);
        $blocks = MailBlocks::clean($campaign['blocks'] ?? []);

        if ($campaign['options']['plain'] ?? false) {
            return $this->plain($subject, $pre, $blocks);
        }

        $body = '';
        foreach ($blocks as $block) {
            $body .= $this->block($block);
        }

        $header = $showHeader ? $this->header() : '<tr><td style="height:12px;line-height:12px;font-size:12px">&nbsp;</td></tr>';

        $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark">'
            .'<title>'.e($subject).'</title><style>'.$this->css().'</style></head>'
            .'<body '.$this->a(['page'], 'margin:0;padding:0;font-family:'.$font.';-webkit-text-size-adjust:100%').'>'
            .'<div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px">'.e($pre).str_repeat('&#8199;&zwnj;', 20).'</div>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '.$this->a(['page']).'><tr><td align="center" style="padding:24px 12px">'
            .'<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" '.$this->a(['card', 'bdc'], 'width:100%;max-width:600px;border:1px solid;border-radius:16px;overflow:hidden;font-family:'.$font.';font-size:13px;line-height:1.6').'>'
            .$header.$body.$this->footer()
            .'</table></td></tr></table></body></html>';
    }

    /**
     * The plain version: reads like a letter. No logo bar, boxes, buttons or pictures (those are
     * what mail apps use to file a message under Promotions); links are ordinary text links.
     */
    private function plain(string $subject, string $pre, array $blocks): string
    {
        $font = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $p = 'margin:0 0 14px';
        $link = fn (string $url, string $label) => '<a href="'.e($this->link($url)).'" '.$this->a(['acc'], 'text-decoration:underline').'>'.$this->t($label).'</a>';

        $body = '';
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'heading':
                    $body .= '<p style="'.$p.';font-weight:700">'.$this->t($b['text']).'</p>';
                    break;
                case 'text':
                    foreach (preg_split("/\n\s*\n/", $this->t($b['text'])) as $para) {
                        if (trim($para) !== '') {
                            $body .= '<p style="'.$p.'">'.nl2br(trim($para), false).'</p>';
                        }
                    }
                    break;
                case 'button':
                    if ($b['label'] !== '' && $b['url'] !== '') {
                        $body .= '<p style="'.$p.'">'.$link($b['url'], $b['label']).'</p>';
                    }
                    break;
                case 'steps':
                    $lines = [];
                    foreach ($b['items'] as $i => $it) {
                        $lines[] = ($i + 1).'. '.$this->t($it['title']).($it['text'] !== '' ? ' – '.$this->t($it['text']) : '');
                    }
                    $body .= $lines ? '<p style="'.$p.'">'.implode('<br>', $lines).'</p>' : '';
                    break;
                case 'list':
                    foreach ($b['items'] as $it) {
                        $more = ($it['link_label'] !== '' && $it['url'] !== '') ? ' '.$link($it['url'], $it['link_label']) : '';
                        $body .= '<p style="'.$p.'"><strong>'.$this->t($it['title']).'</strong><br>'.$this->t($it['text']).$more.'</p>';
                    }
                    break;
                case 'panel':
                    $body .= '<p style="'.$p.'">'.$this->t($b['label']).': <strong>'.$this->t($b['value']).'</strong></p>';
                    break;
                case 'featured':
                    $more = ($b['link_label'] !== '' && $b['url'] !== '') ? '<br>'.$link($b['url'], $b['link_label']) : '';
                    $body .= '<p style="'.$p.'"><strong>'.$this->t($b['title']).'</strong><br>'.nl2br($this->t($b['text']), false).$more.'</p>';
                    break;
                case 'signature':
                    $body .= '<p style="'.$p.'">'.$this->t($b['name']).'<br><span '.$this->a(['mu']).'>'.$this->t($b['role']).'</span></p>';
                    break;
                default:
                    break; // pictures, boxes and previews are left out of the plain version
            }
        }

        $address = config('rezlify.mail.address', 'Radius Tech Solutions, Akure, Nigeria');
        $footer = '<p '.$this->a(['mu'], 'margin:28px 0 0;font-size:12px;line-height:1.6').'>'.e($address).'<br>You get this because you have a Rezlify account. '
            .'<a href="'.e($this->unsubscribe).'" '.$this->a(['mu'], 'text-decoration:underline').'>Unsubscribe</a></p>';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark">'
            .'<title>'.e($subject).'</title><style>'.$this->css().'</style></head>'
            .'<body '.$this->a(['card'], 'margin:0;padding:0;font-family:'.$font.'').'>'
            .'<div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px">'.e($pre).str_repeat('&#8199;&zwnj;', 20).'</div>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '.$this->a(['card']).'><tr><td align="left" style="padding:20px 16px">'
            .'<div '.$this->a(['tx'], 'max-width:560px;font-family:'.$font.';font-size:15px;line-height:1.65').'>'.$body.$footer.'</div>'
            .'</td></tr></table></body></html>';
    }

    /** Subject for one person, with {first_name} filled in. */
    public function subject(string $subject, string $firstName = ''): string
    {
        $this->first = trim($firstName) ?: 'there';

        return $this->mergeRaw($subject);
    }

    /* ------------------------------- pieces ------------------------------- */

    private function header(): string
    {
        $date = CarbonImmutable::now('Africa/Lagos')->format('M Y');

        return '<tr><td style="padding:20px 24px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            .'<td width="37" valign="middle"><img src="'.e($this->base().'/mail/rezlify-mark.png').'" width="28" height="28" alt="Rezlify" style="display:block;border:0;border-radius:7px;width:28px;height:28px"></td>'
            .'<td valign="middle" '.$this->a(['tx'], 'font-size:15px;font-weight:500;letter-spacing:-0.2px').'>Rezlify</td>'
            .'<td align="right" valign="middle" '.$this->a(['mu'], 'font-size:11px').'>'.e($date).'</td>'
            .'</tr></table></td></tr>';
    }

    private function footer(): string
    {
        $address = config('rezlify.mail.address', 'Radius Tech Solutions, Akure, Nigeria');

        return '<tr><td '.$this->a(['ft', 'ln', 'mu'], 'padding:16px 24px 20px;border-top:1px solid;font-size:11px;line-height:1.6')
            .'>'.e($address).'<br>You get this because you have a Rezlify account. '
            .'<a href="'.e($this->unsubscribe).'" '.$this->a(['mu'], 'text-decoration:underline').'>Unsubscribe</a></td></tr>';
    }

    private function block(array $b): string
    {
        return match ($b['type']) {
            'heading' => $this->heading($b),
            'text' => $this->textBlock($b),
            'button' => $this->button($b),
            'image' => $this->image($b),
            'steps' => $this->steps($b),
            'list' => $this->list($b),
            'panel' => $this->panel($b),
            'featured' => $this->featured($b),
            'book' => $this->book($b),
            'site' => $this->site($b),
            'divider' => '<tr><td style="padding:8px 24px"><div '.$this->a(['ln'], 'border-top:1px solid;height:1px;line-height:1px;font-size:1px').'>&nbsp;</div></td></tr>',
            'signature' => $this->signature($b),
            default => '',
        };
    }

    private function heading(array $b): string
    {
        $tag = $b['tag'] !== ''
            ? '<span '.$this->a(['tagbg', 'tagtx', 'tagbd'], 'display:inline-block;border:1px solid;border-radius:999px;padding:3px 10px;font-size:11px;font-weight:500;margin-bottom:14px').'>'.$this->t($b['tag']).'</span><br>'
            : '';

        return '<tr><td style="padding:26px 24px 6px">'.$tag
            .'<div '.$this->a(['tx'], 'font-size:26px;font-weight:500;line-height:1.14;letter-spacing:-0.9px;margin:0 0 6px').'>'.$this->t($b['text']).'</div></td></tr>';
    }

    private function textBlock(array $b): string
    {
        $roles = $b['strong'] ? ['tx'] : ['sb'];
        $html = '';
        foreach (preg_split("/\n\s*\n/", $this->t($b['text'])) as $para) {
            if (trim($para) === '') {
                continue;
            }
            $html .= '<p '.$this->a($roles, 'margin:0 0 14px;font-size:14px;line-height:1.6').'>'.nl2br(trim($para), false).'</p>';
        }

        return $html === '' ? '' : '<tr><td style="padding:8px 24px 0">'.$html.'</td></tr>';
    }

    private function button(array $b): string
    {
        if ($b['label'] === '' || $b['url'] === '') {
            return '';
        }

        return '<tr><td style="padding:6px 24px 14px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
            .'<td '.$this->a(['btn'], 'border-radius:999px').'><a href="'.e($this->link($b['url'])).'" '.$this->a(['btx'], 'display:inline-block;padding:10px 18px;font-size:13px;font-weight:500;text-decoration:none;border-radius:999px').'>'.$this->t($b['label']).'</a></td>'
            .'</tr></table></td></tr>';
    }

    private function image(array $b): string
    {
        if ($b['url'] === '') {
            return '';
        }
        $full = $b['style'] === 'full';
        $w = $full ? 600 : 552;
        $img = '<img src="'.e($this->link($b['url'])).'" width="'.$w.'" alt="'.e($this->mergeRaw($b['alt'])).'" style="display:block;width:100%;max-width:'.$w.'px;height:auto;border:0'.($full ? '' : ';border-radius:12px').'">';
        if ($b['link'] !== '') {
            $img = '<a href="'.e($this->link($b['link'])).'" style="text-decoration:none">'.$img.'</a>';
        }
        $caption = $b['caption'] !== '' ? '<div '.$this->a(['mu'], 'font-size:12px;padding:6px 0 0').'>'.$this->t($b['caption']).'</div>' : '';

        return '<tr><td style="padding:'.($full ? '16px 0 0' : '16px 24px 0').'">'.$img.($full && $caption ? '<div style="padding:0 24px">'.$caption.'</div>' : $caption).'</td></tr>';
    }

    private function steps(array $b): string
    {
        if (! $b['items']) {
            return '';
        }
        $rows = '';
        foreach ($b['items'] as $i => $it) {
            $rows .= '<tr><td '.$this->a(['ln'], 'border-top:1px solid;padding:11px 0').'><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
                .'<td width="34" valign="top"><div '.$this->a(['nb', 'nx'], 'width:22px;height:22px;line-height:22px;border-radius:50%;text-align:center;font-size:11px;font-weight:500').'>'.($i + 1).'</div></td>'
                .'<td valign="top"><div '.$this->a(['tx'], 'font-weight:500').'>'.$this->t($it['title']).'</div>'
                .($it['text'] !== '' ? '<div '.$this->a(['mu']).'>'.$this->t($it['text']).'</div>' : '').'</td></tr></table></td></tr>';
        }

        return '<tr><td style="padding:14px 24px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'.$rows.'</table></td></tr>';
    }

    private function list(array $b): string
    {
        if (! $b['items']) {
            return '';
        }
        $rows = '';
        foreach ($b['items'] as $it) {
            $link = ($it['link_label'] !== '' && $it['url'] !== '')
                ? '<a href="'.e($this->link($it['url'])).'" '.$this->a(['acc'], 'font-weight:500;text-decoration:none').'>'.$this->t($it['link_label']).'</a>'
                : '';
            $rows .= '<tr><td '.$this->a(['ln'], 'border-top:1px solid;padding:11px 0').'><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
                .'<td valign="top"><div '.$this->a(['tx'], 'font-weight:500').'>'.$this->t($it['title']).'</div><div '.$this->a(['mu']).'>'.$this->t($it['text']).'</div></td>'
                .'<td align="right" valign="top" style="padding-left:12px;white-space:nowrap">'.$link.'</td></tr></table></td></tr>';
        }

        return '<tr><td style="padding:10px 24px 0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'.$rows.'</table></td></tr>';
    }

    private function box(string $inner): string
    {
        return '<tr><td style="padding:12px 24px 6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
            .$this->a(['pn', 'bdc'], 'border:1px solid;border-radius:12px').'><tr><td style="padding:14px 16px">'.$inner.'</td></tr></table></td></tr>';
    }

    private function panel(array $b): string
    {
        return $this->box('<div '.$this->a(['mu'], 'font-size:11px').'>'.$this->t($b['label']).'</div>'
            .'<div '.$this->a(['tx'], 'font-size:17px;font-weight:500;letter-spacing:-0.3px').'>'.$this->t($b['value']).'</div>');
    }

    private function featured(array $b): string
    {
        $tag = $b['tag'] !== '' ? '<span '.$this->a(['tagbg', 'tagtx', 'tagbd'], 'display:inline-block;border:1px solid;border-radius:999px;padding:3px 10px;font-size:11px;font-weight:500;margin-bottom:8px').'>'.$this->t($b['tag']).'</span>' : '';
        $link = ($b['link_label'] !== '' && $b['url'] !== '')
            ? '<div style="padding-top:8px"><a href="'.e($this->link($b['url'])).'" '.$this->a(['acc'], 'font-weight:500;text-decoration:none').'>'.$this->t($b['link_label']).'</a></div>' : '';

        return $this->box($tag.'<div '.$this->a(['tx'], 'font-size:15px;font-weight:500').'>'.$this->t($b['title']).'</div>'
            .'<div '.$this->a(['sb']).'>'.nl2br($this->t($b['text']), false).'</div>'.$link);
    }

    private function book(array $b): string
    {
        $chapters = '';
        foreach (array_slice(array_values(array_filter(array_map('trim', explode("\n", $b['chapters'])))), 0, 6) as $i => $title) {
            $chapters .= '<tr><td '.$this->a(['ln', 'sb'], 'border-bottom:1px solid;padding:5px 0;font-size:12px').'><span '.$this->a(['mu'], 'padding-right:8px').'>'.($i + 1).'</span>'.$this->t($title).'</td></tr>';
        }
        $cover = '<table role="presentation" width="84" height="116" cellpadding="0" cellspacing="0" border="0"><tr><td '.$this->a(['cv', 'cvx'], 'width:84px;height:116px;border-radius:4px 8px 8px 4px;padding:12px 10px;vertical-align:top').'>'
            .'<div style="font-size:9px;opacity:0.85">Rezlify Books</div>'
            .'<div style="font-size:13px;font-weight:500;line-height:1.2;padding:14px 0 14px">'.$this->t($b['title']).'</div>'
            .'<div style="font-size:9px;opacity:0.85">'.$this->t($b['author']).'</div></td></tr></table>';

        return $this->box('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            .'<td width="100" valign="middle">'.$cover.'</td><td valign="middle" style="padding-left:6px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'.$chapters.'</table></td></tr></table>');
    }

    private function site(array $b): string
    {
        $tiles = '';
        $rows = array_slice(array_values(array_filter(array_map('trim', explode("\n", $b['tiles'])))), 0, 3);
        foreach ($rows as $row) {
            [$title, $note] = array_pad(array_map('trim', explode('|', $row, 2)), 2, '');
            $tiles .= '<td width="33%" valign="top" style="padding:0 4px"><div '.$this->a(['card', 'bdc'], 'border:1px solid;border-radius:8px;padding:8px;font-size:11px').'>'
                .'<div '.$this->a(['tx'], 'font-size:12px;font-weight:500').'>'.$this->t($title).'</div><div '.$this->a(['sb']).'>'.$this->t($note).'</div></div></td>';
        }

        return $this->box('<div '.$this->a(['card', 'bdc', 'mu'], 'display:inline-block;border:1px solid;border-radius:999px;padding:4px 12px;font-size:11px;margin-bottom:10px').'>'.$this->t($b['address']).'</div>'
            .'<div '.$this->a(['tx'], 'font-size:15px;font-weight:500;letter-spacing:-0.3px').'>'.$this->t($b['name']).'</div>'
            .'<div '.$this->a(['mu'], 'font-size:11px;padding-bottom:10px').'>'.$this->t($b['tagline']).'</div>'
            .($tiles ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'.$tiles.'</tr></table>' : ''));
    }

    private function signature(array $b): string
    {
        return '<tr><td style="padding:8px 24px 18px"><div '.$this->a(['tx'], 'font-size:14px').'>'.$this->t($b['name']).'</div>'
            .'<div '.$this->a(['mu'], 'font-size:13px').'>'.$this->t($b['role']).'</div></td></tr>';
    }

    /* ------------------------------ helpers ------------------------------- */

    /** class="..." style="..." for the given colour roles, plus any extra inline styles. */
    private function a(array $roles, string $extra = ''): string
    {
        $style = '';
        foreach ($roles as $role) {
            [$prop, $light, $dark] = self::ROLES[$role];
            $style .= $prop.':'.($this->mode === 'dark' ? $dark : $light).';';
        }

        // Extra styles first: a border shorthand there would otherwise reset the border colour set by the role.
        return 'class="'.implode(' ', $roles).'" style="'.($extra !== '' ? rtrim($extra, ';').';' : '').$style.'"';
    }

    private function css(): string
    {
        $dark = '';
        foreach (self::ROLES as $role => [$prop, , $color]) {
            $dark .= '.'.$role.'{'.$prop.':'.$color.' !important}';
        }

        return match ($this->mode) {
            'light' => 'body{margin:0}',
            'dark' => $dark,
            default => '@media (prefers-color-scheme:dark){'.$dark.'}',
        };
    }

    /** Escaped text with {first_name} filled in. */
    private function t(string $text): string
    {
        return $this->merge(e($text));
    }

    /** For text that is already escaped. */
    private function merge(string $text): string
    {
        return str_replace(['{first_name}', '{name}'], e($this->first), $text);
    }

    /** For plain text that will be escaped (or used as is) afterwards. */
    private function mergeRaw(string $text): string
    {
        return str_replace(['{first_name}', '{name}'], $this->first, $text);
    }

    /** Paths on our own site become full addresses. */
    private function link(string $url): string
    {
        return str_starts_with($url, '/') ? rtrim((string) config('rezlify.web_url'), '/').$url : $url;
    }

    private function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function firstName(?string $name): string
    {
        return Str::of((string) $name)->trim()->before(' ')->limit(30, '')->toString();
    }
}
