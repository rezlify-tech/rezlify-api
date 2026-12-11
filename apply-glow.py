#!/usr/bin/env python3
"""Adds the Glow design (skincare and cosmetics) to the API. Safe to run twice. Run from the API folder."""
import pathlib, sys

root = pathlib.Path(".")
FOR_GLOW = pathlib.Path(__file__).with_name("for_glow.php.txt").read_text()

p = root / "app/Support/SiteTemplates.php"
s = p.read_text()
if "'glow' => [" in s:
    print("ok   SiteTemplates (already done)")
else:
    anchor = "            'sample_tagline' => 'From the farm to your kitchen.',\n        ],\n"
    if s.count(anchor) != 1:
        sys.exit("STOP SiteTemplates: could not find the end of the Market entry")
    entry = """        'glow' => [
            'name' => 'Glow',
            'category' => 'Beauty & Fashion',
            'blurb' => 'Soft and clean, for skincare, cosmetics and beauty-product shops: a hero with a promise, shop by concern, gentle product pages, delivery or pickup, and Rezlify chat.',
            'accent' => '#7B4B63',
            'mode' => 'light',
            'sample_title' => 'Pure Glow',
            'sample_tagline' => 'Skin that glows, naturally.',
        ],
"""
    p.write_text(s.replace(anchor, anchor + entry))
    print("edit app/Support/SiteTemplates.php")

p = root / "app/Support/SiteStarter.php"
s = p.read_text()
if "function forGlow" in s:
    print("ok   SiteStarter (already done)")
else:
    i = s.rstrip().rfind("}")
    p.write_text(s[:i].rstrip("\n") + "\n" + FOR_GLOW + "}\n")
    print("edit app/Support/SiteStarter.php")
