#!/usr/bin/env python3
"""Adds the Sermon books section: the new section type, and Hearth's sample books. Safe to run twice. Run from the rezlify-api folder."""
import sys
from pathlib import Path

def fail(msg):
    print("FAILED: " + msg)
    sys.exit(1)

# 1. The section type
p = Path("app/Support/SiteSectionTypes.php")
s = p.read_text()
if "'books'" in s:
    print("already done app/Support/SiteSectionTypes.php")
else:
    old = "'categories', 'promos', 'sale',\n    ];"
    if s.count(old) != 1:
        fail("app/Support/SiteSectionTypes.php: could not find the end of the section types")
    p.write_text(s.replace(old, "'categories', 'promos', 'sale', 'books',\n    ];", 1))
    print("changed app/Support/SiteSectionTypes.php")

# 2. The AI helper never invents books
p = Path("app/Services/Ai/SiteWriter.php")
if p.exists():
    s = p.read_text()
    old = "private const NEVER = ['reviews', 'events', 'sermons', 'ministries'];"
    if "'ministries', 'books']" in s:
        print("already done app/Services/Ai/SiteWriter.php")
    elif s.count(old) == 1:
        p.write_text(s.replace(old, "private const NEVER = ['reviews', 'events', 'sermons', 'ministries', 'books'];", 1))
        print("changed app/Services/Ai/SiteWriter.php")
    else:
        fail("app/Services/Ai/SiteWriter.php: could not find the list of sections the writer never fills")

# 3. Hearth's sample books, after its messages
p = Path("app/Support/SiteStarter.php")
s = p.read_text()
a = s.find("private static function forHearth()")
b = s.find("private static function forGrace()", a)
if a < 0 or b < 0:
    fail("app/Support/SiteStarter.php: could not find Hearth's starter")
body = s[a:b]
if "$books = ['books'" in body:
    print("already done app/Support/SiteStarter.php")
else:
    BOOKS = """        $books = ['books', 'shelf', [
            'title' => 'Sermon books',
            'intro' => 'Messages you can read, keep and share.',
            'items' => [
                ['title' => 'Why prayer comes first', 'series' => 'Prayer', 'text' => 'A short note about this book, so people know what they will find inside.', 'photo' => '', 'price' => 'Free', 'pages' => '64 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'The power of forgiveness', 'series' => 'Grace', 'text' => '', 'photo' => '', 'price' => 'Free', 'pages' => '48 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'Walking in love', 'series' => 'Love', 'text' => '', 'photo' => '', 'price' => '₦2,000', 'pages' => '96 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
                ['title' => 'Learning the ways of Jesus', 'series' => 'Discipleship', 'text' => '', 'photo' => '', 'price' => '₦3,500', 'pages' => '120 pages', 'readUrl' => '', 'pdfUrl' => '', 'buyUrl' => ''],
            ],
        ], $anim];

"""
    anchor = "        $events = ['events', 'list', [\n"
    if body.count(anchor) != 1:
        fail("app/Support/SiteStarter.php: could not find where to put Hearth's books")
    body = body.replace(anchor, BOOKS + anchor, 1)
    h = "$mission, $messages, $events, $involved"
    if body.count(h) != 1:
        fail("app/Support/SiteStarter.php: could not find Hearth's home page sections")
    body = body.replace(h, "$mission, $messages, $books, $events, $involved", 1)
    m = "'title' => 'Messages', 'sections' => [$messages]],"
    if body.count(m) != 1:
        fail("app/Support/SiteStarter.php: could not find Hearth's messages page")
    body = body.replace(m, "'title' => 'Messages', 'sections' => [$messages, $books]],", 1)
    p.write_text(s[:a] + body + s[b:])
    print("changed app/Support/SiteStarter.php")
