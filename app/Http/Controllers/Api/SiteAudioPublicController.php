<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteAudio;
use App\Support\ImageStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Lets a visitor of a church website save a message they were listening to. The website only knows the address that
 * plays; we find the recording behind it, and send the file with a proper name. Only recordings that are ready, and
 * only the playing copy, can be fetched this way.
 */
class SiteAudioPublicController extends Controller
{
    public function download(Request $request)
    {
        $url = (string) $request->query('url', '');
        $path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?: ''));
        abort_unless(preg_match('#(users/[^/]+/audio/[^/]+/[^/]+)$#', $path, $m), 404, 'That message is not available.');

        $audio = SiteAudio::where('play_path', $m[1])->first();
        abort_unless($audio && $audio->isReady(), 404, 'That message is not available.');

        $disk = Storage::disk(ImageStore::disk());
        abort_unless($disk->exists($audio->play_path), 404, 'That message is not available.');

        $name = trim((string) preg_replace('/[^\p{L}\p{N} _\-]+/u', '', (string) $request->query('name', '')));
        $name = mb_substr($name !== '' ? $name : (string) preg_replace('/[^\p{L}\p{N} _\-]+/u', '', (string) $audio->title), 0, 100);
        $ext = pathinfo($audio->play_path, PATHINFO_EXTENSION) ?: 'mp3';

        return $disk->response($audio->play_path, trim($name) !== '' ? trim($name).'.'.$ext : 'message.'.$ext, [], 'attachment');
    }
}
