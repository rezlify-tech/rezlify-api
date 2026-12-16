<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ConvertSiteAudio;
use App\Models\SiteAudio;
use App\Support\AudioConvert;
use App\Support\ImageStore;
use Illuminate\Http\File;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A person's audio library. A recording goes up in small pieces (the web app cannot send a big file in one go),
 * is joined here, and is turned into an MP3 that plays on every phone. Both the upload and the MP3 can be downloaded.
 */
class SiteAudioController extends Controller
{
    /** One piece of an upload, in bytes. The web app sends exactly this much at a time (the last piece is smaller). */
    public const CHUNK = 3 * 1024 * 1024;

    public function index(Request $request): JsonResponse
    {
        $list = SiteAudio::where('user_id', $request->user()->id)->latest('id')->get();

        return response()->json(['data' => $list->map(fn (SiteAudio $a) => $a->present())->all(), 'meta' => [
            'used_bytes' => (int) $list->sum(fn (SiteAudio $a) => $a->bytes()),
            'quota_bytes' => SiteAudio::QUOTA_BYTES,
            'max_bytes' => SiteAudio::MAX_BYTES,
            'converter' => AudioConvert::available(),
        ]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->mine($request, $id)->present()]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $audio = $this->mine($request, $id);
        $data = $request->validate(['title' => ['required', 'string', 'max:160']], ['title.required' => 'Give the recording a name.']);
        $audio->update(['title' => trim($data['title'])]);

        return response()->json(['data' => $audio->present()]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $audio = $this->mine($request, $id);
        $audio->forgetFiles();
        $audio->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Sends the upload as it was (file=original) or the MP3 (file=play). */
    public function download(Request $request, int $id)
    {
        $audio = $this->mine($request, $id);
        $original = $request->query('file') === 'original';
        $path = $original ? $audio->original_path : ($audio->play_path ?: $audio->original_path);
        abort_unless($path && Storage::disk(ImageStore::disk())->exists($path), 404, 'That file is not available.');

        $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'mp3';
        $name = (Str::slug($audio->title) ?: 'recording').'.'.$ext;

        return Storage::disk(ImageStore::disk())->response($path, $name, [], 'attachment');
    }

    /* --------------------------------- uploading -------------------------------- */

    /** Starts an upload: checks the file is allowed and there is room, and says how many pieces to send. */
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'size' => ['required', 'integer', 'min:1'],
            'title' => ['nullable', 'string', 'max:160'],
        ]);

        $ext = strtolower(pathinfo($data['name'], PATHINFO_EXTENSION));
        if (! in_array($ext, AudioConvert::ACCEPTED, true)) {
            throw ValidationException::withMessages(['name' => 'That is not a sound file we can use. Try MP3, M4A, WAV, OGG or OPUS.']);
        }
        if (! AudioConvert::playsAsItIs($ext) && ! AudioConvert::available()) {
            throw ValidationException::withMessages(['name' => 'This kind of file needs the audio converter, which is not set up yet. Upload an MP3 or M4A instead.']);
        }
        if ($data['size'] > SiteAudio::MAX_BYTES) {
            throw ValidationException::withMessages(['size' => 'A recording can be up to 100 MB.']);
        }

        $used = (int) SiteAudio::where('user_id', $request->user()->id)->get()->sum(fn (SiteAudio $a) => $a->bytes());
        if ($used + $data['size'] > SiteAudio::QUOTA_BYTES) {
            throw ValidationException::withMessages(['size' => 'Your audio library is full. Delete a recording you no longer need, then try again.']);
        }

        $this->sweep($request->user()->id);

        $id = Str::lower((string) Str::ulid());
        $chunks = (int) ceil($data['size'] / self::CHUNK);
        Storage::disk('local')->put($this->dir($request->user()->id, $id).'/meta.json', json_encode([
            'name' => $data['name'], 'ext' => $ext, 'size' => (int) $data['size'], 'chunks' => $chunks,
            'title' => trim((string) ($data['title'] ?? '')) ?: Str::limit(pathinfo($data['name'], PATHINFO_FILENAME), 150, ''),
        ]));

        return response()->json(['data' => ['id' => $id, 'chunk_size' => self::CHUNK, 'chunks' => $chunks]], 201);
    }

    /** One piece of the file, as the raw body of the request. Sending a piece again replaces it. */
    public function chunk(Request $request, string $upload, int $index): JsonResponse
    {
        $meta = $this->meta($request, $upload);
        abort_if($index < 0 || $index >= $meta['chunks'], 422, 'That piece does not belong to this upload.');

        $body = $request->getContent();
        $expected = $index === $meta['chunks'] - 1 ? $meta['size'] - self::CHUNK * ($meta['chunks'] - 1) : self::CHUNK;
        abort_unless(strlen($body) === $expected, 422, 'That piece arrived incomplete. Please try again.');

        Storage::disk('local')->put($this->dir($request->user()->id, $upload)."/{$index}.part", $body);

        return response()->json(['data' => ['received' => $index]]);
    }

    /** Joins the pieces, keeps the file, and makes it ready to play (now, or in a moment when it must be converted). */
    public function complete(Request $request, string $upload): JsonResponse
    {
        $meta = $this->meta($request, $upload);
        $local = Storage::disk('local');
        $dir = $this->dir($request->user()->id, $upload);

        for ($i = 0; $i < $meta['chunks']; $i++) {
            abort_unless($local->exists("{$dir}/{$i}.part"), 422, 'Some of the file did not arrive. Please send it again.');
        }

        $joined = tempnam(sys_get_temp_dir(), 'audjoin');
        try {
            $out = fopen($joined, 'wb');
            for ($i = 0; $i < $meta['chunks']; $i++) {
                $piece = $local->readStream("{$dir}/{$i}.part");
                stream_copy_to_stream($piece, $out);
                fclose($piece);
            }
            fclose($out);

            if (filesize($joined) !== $meta['size']) {
                throw ValidationException::withMessages(['file' => 'The file did not arrive whole. Please send it again.']);
            }
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($joined);
            if (! preg_match('#^(audio/|video/(mp4|webm|3gpp|x-ms-asf)|application/(ogg|octet-stream|x-ogg))#', $mime)) {
                throw ValidationException::withMessages(['file' => 'That file is not a sound recording.']);
            }

            $disk = Storage::disk(ImageStore::disk());
            $folder = "users/{$request->user()->id}/audio/".Str::lower((string) Str::ulid());
            $original = $disk->putFileAs($folder, new File($joined), "original.{$meta['ext']}", 'public');
            $easy = AudioConvert::playsAsItIs($meta['ext']);

            $audio = new SiteAudio([
                'title' => $meta['title'],
                'original_name' => mb_substr($meta['name'], 0, 200),
                'original_path' => $original,
                'original_bytes' => $meta['size'],
                'play_path' => $easy ? $original : null,
                'play_bytes' => $easy ? $meta['size'] : 0,
                'seconds' => $easy ? AudioConvert::seconds($joined) : null,
                'status' => $easy ? 'ready' : 'processing',
            ]);
            $audio->user_id = $request->user()->id;
            $audio->save();
        } finally {
            @unlink($joined);
        }

        $local->deleteDirectory($dir);

        if (! $easy) {
            ConvertSiteAudio::dispatchAfterResponse($audio->id);
        }

        return response()->json(['data' => $audio->present()], 201);
    }

    /* ---------------------------------- helpers --------------------------------- */

    private function mine(Request $request, int $id): SiteAudio
    {
        return SiteAudio::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }

    private function dir(string $userId, string $upload): string
    {
        return "audio-uploads/{$userId}/{$upload}";
    }

    private function meta(Request $request, string $upload): array
    {
        $file = $this->dir($request->user()->id, $upload).'/meta.json';
        abort_unless(Storage::disk('local')->exists($file), 404, 'That upload was not found. Please start again.');

        return json_decode(Storage::disk('local')->get($file), true) ?: abort(404);
    }

    /** Clears uploads that were started and never finished, after a day. */
    private function sweep(string $userId): void
    {
        $local = Storage::disk('local');
        foreach ($local->directories("audio-uploads/{$userId}") as $dir) {
            $meta = "{$dir}/meta.json";
            if (! $local->exists($meta) || $local->lastModified($meta) < now()->subDay()->getTimestamp()) {
                $local->deleteDirectory($dir);
            }
        }
    }

    /** PUT /me/site/audios/{id}/share : turn the public page of a recording on or off. */
    public function share(\Illuminate\Http\Request $request, $id)
    {
        $audio = $this->mine($request, $id);
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];

        if ($on) {
            if (! $audio->isReady()) {
                return response()->json(['message' => 'This recording is still being made ready. Share it when it has finished.'], 422);
            }
            if (! $audio->share_token) {
                do {
                    $token = strtolower(\Illuminate\Support\Str::random(10));
                } while (\App\Models\SiteAudio::query()->where('share_token', $token)->exists());
                $audio->share_token = $token;
            }
        } else {
            $audio->share_token = null;
        }
        $audio->save();

        return response()->json(['data' => $audio->present()]);
    }
}
