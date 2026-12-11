#!/usr/bin/env python3
"""Adds the Salon design and the day-and-time booking to the API. Safe to run twice. Run from the API folder."""
import pathlib, sys

root = pathlib.Path(".")
FOR_SALON = pathlib.Path(__file__).with_name("for_salon.php.txt").read_text()

def edit(path, old, new, marker):
    p = root / path
    s = p.read_text()
    if marker in s:
        print(f"ok   {path} (already done)")
        return
    if s.count(old) != 1:
        sys.exit(f"STOP {path}: expected one match for {old[:60]!r}, found {s.count(old)}")
    p.write_text(s.replace(old, new))
    print(f"edit {path}")

ENTRY = """        'salon' => [
            'name' => 'Salon',
            'category' => 'Beauty & Fashion',
            'blurb' => 'For hair, nails and makeup: a booking bar on the first screen, services with prices and times, your team, your work, and a booking panel where clients choose a day and a time.',
            'accent' => '#3E6B68',
            'mode' => 'light',
            'sample_title' => 'Maison Bella',
            'sample_tagline' => 'Look good. Book in a minute.',
        ],
"""
p = root / "app/Support/SiteTemplates.php"
s = p.read_text()
if "'salon' => [" in s:
    print("ok   SiteTemplates (already done)")
else:
    anchors = ["            'sample_tagline' => 'Skin that glows, naturally.',\n        ],\n", "            'sample_tagline' => 'From the farm to your kitchen.',\n        ],\n"]
    for a in anchors:
        if s.count(a) == 1:
            p.write_text(s.replace(a, a + ENTRY)); print("edit app/Support/SiteTemplates.php"); break
    else:
        sys.exit("STOP SiteTemplates: could not find where to add Salon")

p = root / "app/Support/SiteStarter.php"
s = p.read_text()
if "function forSalon" in s:
    print("ok   SiteStarter (already done)")
else:
    i = s.rstrip().rfind("}")
    p.write_text(s[:i].rstrip("\n") + "\n" + FOR_SALON + "}\n")
    print("edit app/Support/SiteStarter.php")

C = "app/Http/Controllers/Api/SiteEnquiryController.php"
edit(C, "            'wanted_on' => ['nullable', 'date', 'after_or_equal:today', 'before:+1 year'],\n",
        "            'wanted_on' => ['nullable', 'date', 'after_or_equal:today', 'before:+1 year'],\n            'wanted_time' => ['nullable', 'regex:/^([01]\\d|2[0-3]):[0-5]\\d$/'],\n", "'wanted_time' => ['nullable'")
edit(C, "            'wanted_on' => $data['wanted_on'] ?? null,\n",
        "            'wanted_on' => $data['wanted_on'] ?? null,\n            'wanted_time' => ! empty($data['wanted_on']) ? ($data['wanted_time'] ?? null) : null,\n", "'wanted_time' => ! empty")
edit(C, "            'wanted_on' => $e->wanted_on?->toDateString(),\n",
        "            'wanted_on' => $e->wanted_on?->toDateString(),\n            'wanted_time' => $e->wanted_time,\n", "'wanted_time' => $e->wanted_time")
edit("app/Models/SiteEnquiry.php", "'email', 'wanted_on', 'details'", "'email', 'wanted_on', 'wanted_time', 'details'", "'wanted_on', 'wanted_time'")
edit("app/Support/Emails.php",
     "                $enquiry->wanted_on ? 'They would like: '.$enquiry->wanted_on->format('l, j F Y') : null,\n",
     "                $enquiry->wanted_on ? 'They would like: '.$enquiry->wanted_on->format('l, j F Y').($enquiry->wanted_time ? ' at '.$enquiry->wanted_time : '') : null,\n", "' at '.$enquiry->wanted_time")
