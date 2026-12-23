"""One ticket per booking unless the organiser allows more."""
import sys

FILES = ['app/Models/EventPage.php', 'app/Http/Controllers/Api/PublicEventController.php']
pending = {}
for p in FILES:
    try:
        s = open(p, encoding='utf-8').read()
    except OSError:
        print('FAILED: run this from the API folder (%s is missing). Nothing was changed.' % p)
        sys.exit(1)
    old, new = '$this->max_per_booking ?? 5' if 'Models' in p else '$event->max_per_booking ?? 5', None
    new = old[:-1] + '1'
    if new in s:
        continue
    if s.count(old) != 1:
        print('FAILED: %s does not look as expected. Nothing was changed.' % p)
        sys.exit(1)
    pending[p] = s.replace(old, new)
for p, s in pending.items():
    open(p, 'w', encoding='utf-8').write(s)
print('New events now start at one ticket per booking.')
