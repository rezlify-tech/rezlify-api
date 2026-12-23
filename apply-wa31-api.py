"""Ticket and form emails get the designed layout."""
import re
import sys

MAIL = 'app/Services/EventConfirmation.php'
PAY = 'app/Services/Payments/EventTicketPayments.php'
pending = {}


def fail(why):
    print('FAILED: %s. Nothing was changed.' % why)
    sys.exit(1)


for p in (MAIL, PAY):
    try:
        pending[p] = open(p, encoding='utf-8').read()
    except OSError:
        fail('run this from the API folder (%s is missing)' % p)
if 'TicketMail::send(' in pending[MAIL]:
    print('Already added.')
    sys.exit(0)

old = "Mail::raw($body, fn ($message) => self::dress($message->to($to)->subject($subject), $event));"
if pending[MAIL].count(old) != 1:
    fail('the registration email has changed')
pending[MAIL] = pending[MAIL].replace(old, "\\App\\Support\\TicketMail::send($event, $registration, $body, fn ($message) => self::dress($message->to($to)->subject($subject), $event));")

# The two emails after a payment: a form's and an event's.
pattern = re.compile(r'Mail::raw\(\n(\s*)("Hello \{\$registration->name\},.*?),\n(\s*fn \(\$message\) => .*?),\n(\s*)\);', re.S)
pending[PAY], n = pattern.subn(lambda m: '\\App\\Support\\TicketMail::send(\n%s$event,\n%s$registration,\n%s%s,\n%s,\n%strue,\n%s);' % (m[1], m[1], m[1], m[2], m[3], m[1], m[4]), pending[PAY])
if n != 2:
    fail('the payment emails have changed')

for path, text in pending.items():
    open(path, 'w', encoding='utf-8').write(text)
print('Emails now use the designed layout.')
