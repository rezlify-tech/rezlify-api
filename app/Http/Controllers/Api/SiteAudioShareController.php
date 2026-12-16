<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteAudio;
use App\Support\ImageStore;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The public page of a recording its owner chose to share: a title, a player and a download. Never the original upload. */
class SiteAudioShareController extends Controller
{
    private function shared(string $token): SiteAudio
    {
        abort_unless(preg_match('/^[a-z0-9]{10}$/', $token) === 1, 404);

        $audio = SiteAudio::query()->where('share_token', $token)->first();
        abort_unless($audio && $audio->isReady() && $audio->play_path, 404);

        return $audio;
    }

    public function show(string $token)
    {
        $audio = $this->shared($token);

        return response()->json(['data' => [
            'title' => $audio->title,
            'seconds' => $audio->seconds,
            'url' => ImageStore::url($audio->play_path),
            'created_at' => $audio->created_at?->toIso8601String(),
        ]])->header('Cache-Control', 'no-store');
    }

    public function download(string $token)
    {
        $audio = $this->shared($token);
        $extension = strtolower(pathinfo((string) $audio->play_path, PATHINFO_EXTENSION)) ?: 'mp3';
        $name = (Str::slug((string) $audio->title) ?: 'recording').'.'.$extension;

        $disk = Storage::disk(ImageStore::disk());
        abort_unless($disk->exists($audio->play_path), 404);

        return $disk->download($audio->play_path, $name);
    }
}
