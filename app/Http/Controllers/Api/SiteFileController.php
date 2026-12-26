<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ImageStore;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** PDFs for a website's Downloads section. They are removed with the website. */
class SiteFileController extends Controller
{
    public const MAX_BYTES = 3 * 1024 * 1024;

    /** The most PDFs one website keeps. */
    public const MAX_FILES = 50;

    /** One PDF, as the raw body of the request. */
    public function store(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $body = (string) $request->getContent();

        if ($body === '') {
            throw ValidationException::withMessages(['file' => 'That file arrived empty. Please try again.']);
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'A PDF can be up to 3 MB.']);
        }
        // Both the first bytes and what the file looks like inside, so a renamed file is turned away.
        if (! str_starts_with($body, '%PDF-') || (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) !== 'application/pdf') {
            throw ValidationException::withMessages(['file' => 'That is not a PDF file.']);
        }

        $disk = Storage::disk(ImageStore::disk());
        $folder = "sites/{$site->id}/files";
        if (count($disk->files($folder)) >= self::MAX_FILES) {
            throw ValidationException::withMessages(['file' => 'This website already has '.self::MAX_FILES.' files. Paste a link for any more.']);
        }

        $path = $folder.'/'.Str::lower((string) Str::ulid()).'.pdf';
        $disk->put($path, $body, ['visibility' => 'public', 'ContentType' => 'application/pdf']);

        return response()->json(['data' => ['url' => ImageStore::url($path), 'size' => strlen($body)]], 201);
    }
}
