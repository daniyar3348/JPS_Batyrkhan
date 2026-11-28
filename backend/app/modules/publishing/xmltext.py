"""Text that can go into XML. Control characters (often pasted from PDFs into abstracts) are not allowed in
XML 1.0: one of them would make a whole OAI-PMH page or Crossref deposit unreadable."""

from __future__ import annotations

import re

_ILLEGAL = re.compile("[\x00-\x08\x0b\x0c\x0e-\x1f￾￿]")


def xml_safe(text: str) -> str:
    return _ILLEGAL.sub("", text)
