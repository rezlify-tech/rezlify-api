"""Ticket emails carry the organiser's name, and replies go to them."""
import re
import sys

OWNER = 'app/Http/Controllers/Api/EventController.php'
PAGE = 'app/Models/EventPage.php'
PAY = 'app/Services/Payments/EventTicketPayments.php'
MAIL = 'app/Services/EventConfirmation.php'
pending = {}


def fail(why):
    print('FAILED: %s. Nothing was changed.' % why)
    sys.exit(1)


def swap(path, old, new):
    if pending[path].count(old) != 1:
        fail('%s does not look as expected near: %s' % (path, old.strip()[:70]))
    pending[path] = pending[path].replace(old, new)


for p in (OWNER, PAGE, PAY, MAIL):
    try:
        pending[p] = open(p, encoding='utf-8').read()
    except OSError:
        fail('run this from the API folder (%s is missing)' % p)
if "'sender_name'" in pending[PAGE]:
    print('Already added.')
    sys.exit(0)

swap(PAGE, "'kind', 'title', 'short_code',", "'kind', 'title', 'sender_name', 'reply_to', 'short_code',")
swap(PAGE, "            'join_url' => $this->join_url,\n", "            'join_url' => $this->join_url,\n            'sender_name' => $this->sender_name,\n            'reply_to' => $this->reply_to,\n")

swap(OWNER, "            'subtitle' => ['sometimes', 'nullable', 'string', 'max:160'],\n",
     """            'subtitle' => ['sometimes', 'nullable', 'string', 'max:160'],
            // No addresses or links in a name, and nobody poses as Rezlify's own staff.
            'sender_name' => ['sometimes', 'nullable', 'string', 'max:60', 'not_regex:~[@<>"\\\\r\\\\n]|://|rezlify.*(support|admin|security|billing|team)~i'],
            'reply_to' => ['sometimes', 'nullable', 'email', 'max:160'],
""")

pending[PAY], n = re.subn(r'\$message->to\(\$registration->email\)->subject\((\"[^\"]*\")\)',
                          lambda m: '\\App\\Services\\EventConfirmation::dress($message->to($registration->email)->subject(%s), $event)' % m[1], pending[PAY])
if n != 2:
    fail('the ticket emails for payments have changed')

swap(MAIL, "$message->to($to)->subject($subject))", "self::dress($message->to($to)->subject($subject), $event))")
swap(MAIL, "    public static function send(", """    /** Puts the organiser's name on an email and sends replies to them. The address itself stays ours. */
    public static function dress($message, EventPage $event)
    {
        if ($event->sender_name) {
            $name = str_contains(Str::lower($event->sender_name), 'rezlify') ? $event->sender_name : "{$event->sender_name} via Rezlify";
            $message->from((string) config('mail.from.address'), $name);
        }
        if ($event->reply_to) {
            $message->replyTo($event->reply_to, $event->sender_name ?: null);
        }

        return $message;
    }

    public static function send(""")

for path, text in pending.items():
    open(path, 'w', encoding='utf-8').write(text)
print('Sender name and reply address added.')
