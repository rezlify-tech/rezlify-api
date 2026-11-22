<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingDelivery;
use App\Models\BookingDeliveryFile;
use App\Models\User;
use App\Services\Bookings\BookingDeliveries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Online delivery (see App\Services\Bookings\BookingDeliveries):
 *   POST   /api/bookings/{id}/upload-url                                   provider: a 30-minute link to upload files to
 *   POST   /api/delivery-uploads/{booking}/{user}?signature=…   multipart: file   the browser, straight to the API
 *   DELETE /api/bookings/{id}/uploads/{file}                               provider: remove an upload before handing over
 *   POST   /api/bookings/{id}/deliveries   { message?, links[]?, file_ids[]? }   provider: hand over
 *   POST   /api/bookings/{id}/changes      { message }                     customer: ask for a change
 *   GET    /api/bookings/{id}/deliveries/{d}/files/{f}                      either side: download (with the session)
 *   GET    /api/delivery-files/{f}?signature=…                              download with the signed link in the booking (2 hours)
 * Accepting the work is POST /api/bookings/{id}/confirm.
 */
class BookingDeliveryController extends Controller
{
    /** How long an upload link works. */
    public const UPLOAD_URL_MINUTES = 30;

    public function __construct(private BookingDeliveries $deliveries, private BookingController $bookings) {}

    public function uploadUrl(Request $request, string $id): JsonResponse
    {
        $booking = $this->bookings->findFor($request->user(), $id);
        $this->deliveries->canHandOver($booking, $request->user());

        $expires = now()->addMinutes(self::UPLOAD_URL_MINUTES);

        return response()->json(['data' => [
            // Signed on the path only, so it works whatever host or scheme the request came through.
            'url' => rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('delivery-upload', $expires, ['booking' => $booking->id, 'user' => $request->user()->id], absolute: false),
            'expiresAt' => $expires->toIso8601String(),
            'maxFiles' => BookingDelivery::MAX_FILES,
            'maxFileMb' => intdiv(BookingDelivery::MAX_FILE_KB, 1024),
            'extensions' => BookingDelivery::EXTENSIONS,
        ]]);
    }

    /** The browser uploads one file here, with the signed link (no session needed). */
    public function upload(Request $request, string $booking, string $user): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:'.BookingDelivery::MAX_FILE_KB, 'extensions:'.implode(',', BookingDelivery::EXTENSIONS)],
        ], [
            'file.max' => 'Each file can be up to '.intdiv(BookingDelivery::MAX_FILE_KB, 1024).' MB. Share bigger files with a link instead.',
            'file.extensions' => 'That file type isn\'t supported. Put it in a zip file, or share a link.',
            'file.uploaded' => 'The file didn\'t upload. Please try again, or share a link.',
        ]);

        $b = Booking::with('shop')->findOrFail($booking);
        $u = User::findOrFail($user);
        $row = $this->deliveries->upload($b, $u, $request->file('file'));

        return response()->json(['data' => ['id' => $row->id, 'name' => $row->name, 'size' => $row->size]], 201);
    }

    public function removeUpload(Request $request, string $id, int $file): JsonResponse
    {
        $booking = $this->bookings->findFor($request->user(), $id);
        $this->deliveries->removeUpload($booking, $request->user(), $file);

        return response()->json(['message' => 'Removed.']);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $booking = $this->bookings->findFor($request->user(), $id);

        // Links: accept "drive.google.com/..." as well as full addresses.
        $links = collect((array) $request->input('links', []))
            ->map(fn ($l) => trim((string) $l))
            ->filter()
            ->map(fn ($l) => preg_match('#^https?://#i', $l) ? $l : "https://{$l}")
            ->values()
            ->all();
        $request->merge(['links' => $links]);

        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
            'links' => ['array', 'max:'.BookingDelivery::MAX_LINKS],
            'links.*' => ['url:http,https', 'max:500'],
            'file_ids' => ['array', 'max:'.BookingDelivery::MAX_FILES],
            'file_ids.*' => ['integer'],
        ], [
            'links.*.url' => 'Check the link. It should look like https://drive.google.com/…',
            'links.max' => 'Add up to '.BookingDelivery::MAX_LINKS.' links.',
            'file_ids.max' => 'Add up to '.BookingDelivery::MAX_FILES.' files. Put the rest in a zip file or a link.',
        ]);

        $this->deliveries->deliver($booking, $request->user(), $data['message'] ?? null, $data['links'] ?? [], $data['file_ids'] ?? []);

        return $this->respond($request, $id, 'Handed over. We\'ve told the customer, and you\'ll be paid when they accept.');
    }

    public function changes(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'min:10', 'max:2000']], [
            'message.required' => 'Say what you\'d like changed.',
            'message.min' => 'Say a little more about what you\'d like changed.',
        ]);
        $booking = $this->bookings->findFor($request->user(), $id);
        $this->deliveries->requestChanges($booking, $request->user(), $data['message']);

        return $this->respond($request, $id, 'Sent. The money stays held until they hand over again and you accept.');
    }

    public function file(Request $request, string $id, int $delivery, int $file): StreamedResponse
    {
        $booking = $this->bookings->findFor($request->user(), $id);
        $f = BookingDeliveryFile::query()
            ->whereKey($file)
            ->where('booking_id', $booking->id)
            ->where('booking_delivery_id', $delivery)
            ->firstOrFail();

        return $this->download($f);
    }

    /** A download with the signed link from the booking (no session needed). */
    public function signedFile(int $file): StreamedResponse
    {
        $f = BookingDeliveryFile::query()->whereKey($file)->whereNotNull('booking_delivery_id')->firstOrFail();

        return $this->download($f);
    }

    /** The signed download link the booking shows (valid for 2 hours). */
    public static function signedUrl(BookingDeliveryFile $f): string
    {
        return rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('delivery-file', now()->addHours(2), ['file' => $f->id], absolute: false);
    }

    private function download(BookingDeliveryFile $f): StreamedResponse
    {
        abort_unless(Storage::disk('local')->exists($f->path), 404);

        return Storage::disk('local')->download($f->path, $f->name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function respond(Request $request, string $id, string $message): JsonResponse
    {
        $fresh = $this->bookings->findFor($request->user(), $id);

        return response()->json(['data' => $this->bookings->present($fresh, $request->user()), 'message' => $message]);
    }
}
