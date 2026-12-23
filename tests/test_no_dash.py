"""Длинное тире на страницах сайта не используем (просьба владельца): ни в текстах, ни в заголовках, ни в разметке."""
import html
import re
import unittest
from pathlib import Path

DIST = Path(__file__).resolve().parent.parent / "dist"
SKIP = ("/lp/", "/aizhan/")   # рекламные страницы и материалы заказчиков: их тексты не наши


class NoDash(unittest.TestCase):
    def test_no_em_dash(self):
        bad = []
        for p in DIST.rglob("*.html"):
            if any(s in p.as_posix() for s in SKIP):
                continue
            t = html.unescape(re.sub(r"<!--.*?-->", "", p.read_text(encoding="utf-8"), flags=re.S))
            bad += [f"{p.relative_to(DIST)}: …{t[max(0, m.start() - 40):m.start() + 20]}…" for m in re.finditer("\u2014", t)]
        self.assertEqual(bad, [], "длинное тире в текстах")
