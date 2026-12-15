<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookDiscountCode;
use App\Models\SermonBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Discount codes for a book: the author makes them, and readers try them on the buying page. */
class BookDiscountController extends Controller
{
    private const MAX_PER_BOOK = 20;

    private const INVALID = 'That code is not valid.';

    /** GET /api/me/books/{id}/codes */
    public function index(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);

        return response()->json(['data' => BookDiscountCode::where('sermon_book_id', $book->id)->latest('id')->get()->map(fn (BookDiscountCode $c) => $this->present($c))->all()]);
    }

    /** POST /api/me/books/{id}/codes {code, percent, ends_on?, max_uses?} */
    public function store(Request $request, int $id): JsonResponse
    {
        $book = $this->mine($request, $id);
        $request->merge(['code' => BookDiscountCode::clean($request->input('code'))]);

        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z0-9]{3,20}$/'],
            'percent' => ['required', 'integer', 'min:5', 'max:90'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:today', 'before:+2 years'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [
            'code.regex' => 'Use 3 to 20 letters or numbers, like LAUNCH20.',
            'percent.min' => 'The smallest discount is 5%.',
            'percent.max' => 'The biggest discount is 90%.',
            'ends_on.after_or_equal' => 'Pick today or a day to come.',
        ]);

        if (BookDiscountCode::where('sermon_book_id', $book->id)->where('code', $data['code'])->exists()) {
            return response()->json(['message' => 'You already have a code called '.$data['code'].'.', 'errors' => ['code' => ['You already have a code called '.$data['code'].'.']]], 422);
        }
        if (BookDiscountCode::where('sermon_book_id', $book->id)->count() >= self::MAX_PER_BOOK) {
            return response()->json(['message' => 'A book can have up to '.self::MAX_PER_BOOK.' codes. Delete one you no longer need.'], 422);
        }

        $code = new BookDiscountCode([
            'code' => $data['code'],
            'percent' => $data['percent'],
            'ends_at' => filled($data['ends_on'] ?? null) ? now()->parse($data['ends_on'])->endOfDay() : null,
            'max_uses' => $data['max_uses'] ?? null,
            'active' => true,
        ]);
        $code->sermon_book_id = $book->id;
        $code->user_id = $request->user()->id;
        $code->save();

        return response()->json(['data' => $this->present($code)], 201);
    }

    /** DELETE /api/me/books/{id}/codes/{codeId}: sales already made keep their price. */
    public function destroy(Request $request, int $id, int $codeId): JsonResponse
    {
        $book = $this->mine($request, $id);
        BookDiscountCode::where('sermon_book_id', $book->id)->whereKey($codeId)->firstOrFail()->delete();

        return response()->json(['data' => BookDiscountCode::where('sermon_book_id', $book->id)->latest('id')->get()->map(fn (BookDiscountCode $c) => $this->present($c))->all()]);
    }

    /** POST /api/public/books/{token}/code {code}: what the book would cost with this code. One answer for every kind of "no". */
    public function check(Request $request, string $token): JsonResponse
    {
        $book = SermonBook::where('share_token', $token)->whereNotNull('paid_at')->whereNotNull('sale_price')->firstOrFail();
        $request->validate(['code' => ['required', 'string', 'max:40']]);

        $code = self::lookup($book, (string) $request->input('code'));
        $worked = $code?->discount((int) $book->sale_price);
        if (! $code || ! $worked) {
            return response()->json(['message' => self::INVALID], 422);
        }

        return response()->json(['data' => ['code' => $code->code, 'percent' => $code->percent] + $worked]);
    }

    /** The code a reader typed, if it is a working code for this book. */
    public static function lookup(SermonBook $book, string $typed): ?BookDiscountCode
    {
        $clean = BookDiscountCode::clean($typed);
        if ($clean === '') {
            return null;
        }
        $code = BookDiscountCode::where('sermon_book_id', $book->id)->where('code', $clean)->first();

        return $code && $code->usable() ? $code : null;
    }

    /** PATCH /api/me/books/{id}/codes/{codeId} {show_on_site}: show this code as the offer on the author's website. Only one code per book can be shown. */
    public function site(Request $request, int $id, int $codeId): JsonResponse
    {
        $book = $this->mine($request, $id);
        $data = $request->validate(['show_on_site' => ['required', 'boolean']]);
        $code = BookDiscountCode::where('sermon_book_id', $book->id)->whereKey($codeId)->firstOrFail();

        if ($data['show_on_site']) {
            BookDiscountCode::where('sermon_book_id', $book->id)->where('id', '!=', $code->id)->update(['show_on_site' => false]);
        }
        $code->show_on_site = (bool) $data['show_on_site'];
        $code->save();

        return response()->json(['data' => BookDiscountCode::where('sermon_book_id', $book->id)->latest('id')->get()->map(fn (BookDiscountCode $c) => $this->present($c))->all()]);
    }

    /** The offer a book's tile on the author's website may show: the best working code the author chose to show, or null. Anyone can see it. */
    public static function offerFor(SermonBook $book): ?array
    {
        $price = (int) $book->sale_price;
        if ($price < 1) {
            return null;
        }
        $best = null;
        foreach (BookDiscountCode::where('sermon_book_id', $book->id)->where('show_on_site', true)->get() as $c) {
            $worked = $c->usable() ? $c->discount($price) : null;
            if ($worked && (! $best || $c->percent > $best['percent'])) {
                $best = ['code' => $c->code, 'percent' => $c->percent, 'original' => $worked['original'], 'final' => $worked['final'], 'ends_on' => $c->ends_at?->toDateString()];
            }
        }

        return $best;
    }

    private function present(BookDiscountCode $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'percent' => $c->percent,
            'ends_on' => $c->ends_at?->toDateString(),
            'max_uses' => $c->max_uses,
            'used' => $c->paidUses(),
            'working' => $c->usable(),
            'show_on_site' => (bool) $c->show_on_site,
        ];
    }

    private function mine(Request $request, int $id): SermonBook
    {
        return SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
    }
}
