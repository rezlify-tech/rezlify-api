#!/usr/bin/env python3
"""Adds the admin route for paid website publishing. Safe to run twice. Run from the API folder."""
import pathlib, sys

p = pathlib.Path("routes/api.php")
s = p.read_text()
if "Admin\\SitePublishingController" in s:
    print("ok   routes/api.php (already there)")
    sys.exit(0)
anchor = '    // Custom website requests ("Talk to our experts")\n'
if s.count(anchor) != 1:
    sys.exit("STOP routes/api.php: could not find the one place to add the route")
add = """    // Paid website publishing: who has paid, whose time is ending, which websites are paused.
    Route::middleware($can('money.confirm'))->get('/website-publishing', [\\App\\Http\\Controllers\\Api\\Admin\\SitePublishingController::class, 'index']);

"""
p.write_text(s.replace(anchor, add + anchor))
print("edit routes/api.php")
