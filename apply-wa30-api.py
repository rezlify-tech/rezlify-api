"""Lets the editor ask whether a short link is free."""
import sys

OWNER = 'app/Http/Controllers/Api/EventController.php'
ROUTES = 'routes/api.php'
pending = {}


def fail(why):
    print('FAILED: %s. Nothing was changed.' % why)
    sys.exit(1)


for p in (OWNER, ROUTES):
    try:
        pending[p] = open(p, encoding='utf-8').read()
    except OSError:
        fail('run this from the API folder (%s is missing)' % p)
if 'function shortCheck(' in pending[OWNER]:
    print('Already added.')
    sys.exit(0)

anchor = '    private function validated('
if pending[OWNER].count(anchor) != 1:
    fail('%s does not look as expected' % OWNER)
pending[OWNER] = pending[OWNER].replace(anchor, """    /** GET /api/me/short-link : can this short link be saved? */
    public function shortCheck(Request $request): \\Illuminate\\Http\\JsonResponse
    {
        $code = strtolower(trim((string) $request->query('code')));
        $message = match (true) {
            strlen($code) < 3 => 'Use at least 3 letters or numbers.',
            strlen($code) > 40 => 'Keep it to 40 characters or fewer.',
            ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $code) => 'Use letters, numbers and single dashes only.',
            EventPage::query()->where('short_code', $code)->where('id', '!=', (string) $request->query('event'))->exists() => 'That short link is already taken.',
            default => null,
        };

        return response()->json(['available' => $message === null, 'message' => $message ?? 'This short link is free.']);
    }

""" + anchor)
pending[ROUTES] = pending[ROUTES].rstrip('\n') + """

// Whether a short link is free, asked while the organiser types.
Route::middleware(['auth:sanctum', 'throttle:120,1,short-check'])->get('/me/short-link', [\\App\\Http\\Controllers\\Api\\EventController::class, 'shortCheck']);
"""
for path, text in pending.items():
    open(path, 'w', encoding='utf-8').write(text)
print('Short link check added.')
