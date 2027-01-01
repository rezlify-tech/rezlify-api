<?php

namespace App\Services\Rezai;

use Illuminate\Support\Facades\File;

/** Points the forms marked data-rz-form at us. The model never writes where a form goes; we do. */
class Forms
{
    public static function wireFolder(string $folder, string $action): void
    {
        foreach (File::allFiles($folder) as $file) {
            if (strtolower($file->getExtension()) === 'html' && str_contains($html = $file->getContents(), 'data-rz-form')) {
                File::put($file->getPathname(), self::wire($html, $action));
            }
        }
    }

    public static function wire(string $html, string $action): string
    {
        return preg_replace_callback('/<form\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i', function (array $m) use ($action) {
            if (! preg_match('/\sdata-rz-form\b(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?/i', $m[1], $found)) {
                return $m[0];
            }
            $name = e(trim(html_entity_decode(($found[1] ?? '').($found[2] ?? ''), ENT_QUOTES)) ?: 'Message');
            $kept = preg_replace('/\s(?:action|method|enctype|target)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', rtrim($m[1], " /"));

            return '<form'.$kept.' method="post" action="'.e($action).'" accept-charset="utf-8">'
                .'<input type="hidden" name="rz_form" value="'.$name.'">'
                // People never see this one. Programs that fill in everything do.
                .'<input type="text" name="rz_hp" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px">';
        }, $html) ?? $html;
    }
}
