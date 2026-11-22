<?php

namespace App\Services\Bookings;

use App\Models\Booking;
use App\Models\BookingDelivery;
use App\Models\BookingDeliveryFile;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Handing work over online.
 *   upload           provider: one file, straight to the API (big files can't pass through the website)
 *   deliver          provider: the uploaded files and any links → the work counts as done, and the
 *                    customer has booking_release_hours to accept, ask for a change, or report a problem
 *   requestChanges   customer: within the agreed rounds of changes → back to the provider,
 *                    and the clock stops until they deliver again
 * Accepting is the existing "confirm" (BookingMoney), which pays the provider.
 */
class BookingDeliveries
{
    public function canHandOver(Booking $booking, User $provider): void
    {
        $this->require($booking->shop?->user_id === $provider->id, 'Only the provider can hand over the work.', 403);
        $this->require($booking->status === Booking::PAID, 'You can hand over work once the customer has paid, and before the job is closed.', 409);
        $this->require($booking->done_at === null, 'You\'ve already handed over. Wait for the customer to accept or ask for a change.', 409);
    }

    public function upload(Booking $booking, User $provider, UploadedFile $file): BookingDeliveryFile
    {
        $this->canHandOver($booking, $provider);
        $waiting = BookingDeliveryFile::where('booking_id', $booking->id)->whereNull('booking_delivery_id')->count();
        $this->require($waiting < BookingDeliveryFile::MAX_WAITING, 'Too many files waiting. Hand over what you have, or remove some.', 422);

        $path = $file->storeAs("deliveries/{$booking->id}", Str::random(24).'.'.strtolower($file->getClientOriginalExtension()), 'local');

        $row = new BookingDeliveryFile([
            'path' => $path,
            'name' => self::safeName($file->getClientOriginalName()),
            'size' => (int) $file->getSize(),
            'mime' => $file->getClientMimeType(),
        ]);
        $row->booking_id = $booking->id;
        $row->uploaded_by = $provider->id;
        $row->save();

        return $row;
    }

    /** @param int[] $fileIds uploads to attach */
    public function deliver(Booking $booking, User $provider, ?string $message, array $links, array $fileIds): BookingDelivery
    {
        $this->canHandOver($booking, $provider);
        $fileIds = array_values(array_unique(array_map('intval', $fileIds)));
        $this->require($fileIds || $links, 'Add at least one file or link.', 422);
        $this->require(count($fileIds) <= BookingDelivery::MAX_FILES, 'Add up to '.BookingDelivery::MAX_FILES.' files. Put the rest in a zip file or a link.', 422);

        $hours = (int) AppSettings::get('booking_release_hours');

        $delivery = DB::transaction(function () use ($booking, $provider, $message, $links, $fileIds, $hours) {
            $locked = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $this->require($locked->done_at === null, 'You\'ve already handed over. Wait for the customer to accept or ask for a change.', 409);

            $files = BookingDeliveryFile::query()
                ->whereIn('id', $fileIds)
                ->where('booking_id', $locked->id)
                ->where('uploaded_by', $provider->id)
                ->whereNull('booking_delivery_id')
                ->get();
            $this->require($files->count() === count($fileIds), 'Some files didn\'t finish uploading. Please add them again.', 422);

            $delivery = $locked->deliveries()->create([
                'number' => (int) $locked->deliveries()->max('number') + 1,
                'message' => $message !== null && trim($message) !== '' ? trim($message) : null,
                'links' => $links ?: null,
            ]);
            BookingDeliveryFile::whereIn('id', $files->pluck('id'))->update(['booking_delivery_id' => $delivery->id]);

            $locked->forceFill(['done_at' => now(), 'release_at' => now()->addHours($hours)])->save();

            return $delivery;
        });

        Emails::bookingDelivered($booking->fresh(['shop.user', 'customer']), $delivery, $hours);

        return $delivery->load('files');
    }

    /** Provider: take back a file uploaded by mistake (before handing over). */
    public function removeUpload(Booking $booking, User $provider, int $fileId): void
    {
        $file = BookingDeliveryFile::query()
            ->whereKey($fileId)
            ->where('booking_id', $booking->id)
            ->where('uploaded_by', $provider->id)
            ->whereNull('booking_delivery_id')
            ->firstOrFail();
        Storage::disk('local')->delete($file->path);
        $file->delete();
    }

    public function requestChanges(Booking $booking, User $customer, string $message): BookingDelivery
    {
        $this->require($booking->customer_id === $customer->id, 'Only the customer can ask for changes.', 403);
        $latest = $booking->deliveries()->reorder()->latest('number')->first();
        $this->require($booking->status === Booking::PAID && $booking->done_at !== null && $latest?->status === BookingDelivery::SUBMITTED, 'There\'s no delivery waiting for your answer.', 409);

        $used = self::changesUsed($booking);
        $allowed = $booking->revisionsAllowed();
        $this->require($used < $allowed, $allowed === 0
            ? 'Your agreement doesn\'t include changes. Accept the work, or report a problem if it isn\'t what you agreed.'
            : "You've used all {$allowed} rounds of changes in your agreement. Accept the work, or report a problem if it isn't what you agreed.", 422);

        DB::transaction(function () use ($booking, $latest, $message) {
            $latest->forceFill(['status' => BookingDelivery::CHANGES, 'response' => trim($message), 'responded_at' => now()])->save();
            // Back with the provider: the automatic payment waits for the next delivery.
            $booking->forceFill(['done_at' => null, 'release_at' => null])->save();
        });

        Emails::bookingChangesRequested($booking->fresh(['shop.user', 'customer']), $latest->fresh(), $used + 1, $allowed);

        return $latest->fresh('files');
    }

    /** Uploads never handed over: delete them. Returns how many. */
    public function clearUnattached(): int
    {
        $count = 0;
        BookingDeliveryFile::query()
            ->whereNull('booking_delivery_id')
            ->where('created_at', '<', now()->subHours(BookingDeliveryFile::UNATTACHED_HOURS))
            ->each(function (BookingDeliveryFile $f) use (&$count) {
                Storage::disk('local')->delete($f->path);
                $f->delete();
                $count++;
            });

        return $count;
    }

    public static function changesUsed(Booking $booking): int
    {
        return $booking->relationLoaded('deliveries')
            ? $booking->deliveries->where('status', BookingDelivery::CHANGES)->count()
            : $booking->deliveries()->where('status', BookingDelivery::CHANGES)->count();
    }

    /** A plain file name to show and download as ("Logo final.svg"), without paths or odd characters. */
    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\pL\pN ._()\-]+/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '', ' .');

        return Str::limit($name !== '' ? $name : 'file', 150, '');
    }

    private function require(bool $ok, string $message, int $status = 422): void
    {
        if (! $ok) {
            throw new HttpException($status, $message);
        }
    }
}
