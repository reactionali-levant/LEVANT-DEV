"""Tests for the resolver, with Telegram replaced by a dictionary.

    python tools/telegram-sender-import/test_resolve.py

Deliberately stdlib-only and network-free: the point of splitting resolution
from provisioning is that this half can be proved without an account, a session
or a rate limit. Telethon is not imported here at all.
"""

from __future__ import annotations

import csv
import json
import sys
import tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))

from resolve import (  # noqa: E402
    Cache,
    display_name_of,
    generated_email,
    normalize_username,
    read_roster,
    resolve_all,
    write_csv,
)

DOMAIN = "bot-senders.invalid"

PASSED = 0
FAILURES: list[str] = []


def check(condition: bool, message: str) -> None:
    global PASSED
    if condition:
        PASSED += 1
    else:
        FAILURES.append(message)


class FakeDirectory:
    """Telegram, as far as resolution is concerned."""

    def __init__(self, people: dict[str, dict[str, object]]) -> None:
        self.people = {k.lower(): v for k, v in people.items()}
        self.calls: list[str] = []

    def lookup(self, username: str) -> dict[str, object]:
        self.calls.append(username)
        record = self.people.get(username.lower())
        if record is None:
            raise LookupError("not_found")
        return record


def person(user_id: int, first: str = "Ahmad", last: str = "Ali", **extra):
    return {"kind": "user", "id": user_id, "first_name": first, "last_name": last,
            "is_bot": False, "username": None, **extra}


def resolve(pairs, people, cache_path=None, delay=0.0):
    cache = Cache(cache_path or Path(tempfile.mkdtemp()) / "cache.json").load()
    directory = FakeDirectory(people)
    results = resolve_all(pairs, directory, cache, DOMAIN, delay=delay, sleep=lambda _s: None)
    return results, directory, cache


# ---- normalisation --------------------------------------------------------

check(normalize_username("  @someone ") == "someone", "a leading @ and padding are stripped")
check(normalize_username("https://t.me/someone") == "someone", "a t.me link is stripped")
check(normalize_username("t.me/someone") == "someone", "a bare t.me prefix is stripped")
check(normalize_username("SomeOne") == "SomeOne", "case is preserved for reporting")
check(normalize_username("") == "", "a blank stays blank rather than becoming a match")

# Comparison folds case even though display does not: Telegram treats
# usernames case-insensitively, so @Ahmad and @ahmad are one person.
results, directory, _ = resolve(
    [("A115", "@Ahmad"), ("A116", "@ahmad")], {"ahmad": person(111)}
)
check(results[0].status == "ok", "the first spelling resolves")
check(results[1].status == "duplicate", "a case variant of the same username is a duplicate")
check(len(directory.calls) == 1, "the duplicate cost no second lookup")

# ---- resolution -----------------------------------------------------------

results, _, _ = resolve([("A115", "@ahmad")], {"ahmad": person(555, "Ahmad", "Ali")})
check(results[0].user_id == "555", "the numeric id is what gets carried")
check(results[0].display_name == "Ahmad Ali", "the display name is first + last")
check(results[0].status == "ok", "a plain person resolves")

results, _, _ = resolve([("A115", "@onlyfirst")], {"onlyfirst": person(556, "Sara", "")})
check(results[0].display_name == "Sara", "a missing last name is not padded")

results, _, _ = resolve([("A115", "@nameless")], {"nameless": person(557, "", "")})
check(results[0].display_name == "nameless", "with no name at all the username stands in")

# ---- refusals -------------------------------------------------------------

results, _, _ = resolve([("A115", "@somebot")], {"somebot": person(1, is_bot=True)})
check(results[0].status == "invalid" and results[0].error == "is_a_bot", "a bot is refused by name")

results, _, _ = resolve([("A115", "@somechannel")], {"somechannel": {"kind": "channel"}})
check(results[0].status == "invalid" and results[0].error == "is_a_channel", "a channel is refused")

results, _, _ = resolve([("A115", "@somegroup")], {"somegroup": {"kind": "chat"}})
check(results[0].status == "invalid" and results[0].error == "is_a_chat", "a group is refused")

results, _, _ = resolve([("A115", "@ghost")], {})
check(results[0].status == "not_found", "an unoccupied username is not found")

results, _, _ = resolve([("A115", "")], {})
check(results[0].status == "invalid" and results[0].error == "username_missing", "a blank username is refused")

results, _, _ = resolve([("", "@ahmad")], {"ahmad": person(1)})
check(results[0].status == "invalid" and results[0].error == "entity_missing", "a blank entity is refused")

results, _, _ = resolve([("A115", "@no")], {})
check(results[0].status == "invalid" and results[0].error == "username_malformed",
      "a username too short to be real is refused before any lookup")

results, _, _ = resolve([("A115", "@bad-chars!")], {})
check(results[0].status == "invalid", "punctuation Telegram does not allow is refused")

# Every refusal keeps the row. A resolver that dropped rows would make the
# output silently shorter than the roster, which nobody would notice.
results, _, _ = resolve(
    [("A115", "@ahmad"), ("A116", "@ghost"), ("A117", "@somebot")],
    {"ahmad": person(1), "somebot": person(2, is_bot=True)},
)
check(len(results) == 3, "a refused row is reported, never dropped")
check([r.row for r in results] == [2, 3, 4], "row numbers stay aligned with the roster")

# ---- caching --------------------------------------------------------------

with tempfile.TemporaryDirectory() as tmp:
    cache_path = Path(tmp) / "cache.json"
    people = {"ahmad": person(999)}

    _, first_run, cache = resolve([("A115", "@ahmad")], people, cache_path)
    cache.save()
    check(len(first_run.calls) == 1, "the first run asks Telegram")

    cache2 = Cache(cache_path).load()
    second = FakeDirectory(people)
    again = resolve_all([("A115", "@ahmad")], second, cache2, DOMAIN, delay=0.0, sleep=lambda _s: None)
    check(len(second.calls) == 0, "a rerun asks Telegram nothing")
    check(again[0].user_id == "999", "and still produces the same id")

    stored = json.loads(cache_path.read_text(encoding="utf-8"))
    check("ahmad" in stored, "the cache is keyed by the folded username")

# A refusal must NOT be cached: a free username today may be a person tomorrow,
# and a stale miss is indistinguishable from a fresh one.
with tempfile.TemporaryDirectory() as tmp:
    cache_path = Path(tmp) / "cache.json"
    _, _, cache = resolve([("A115", "@ghost")], {}, cache_path)
    cache.save()
    check(json.loads(cache_path.read_text(encoding="utf-8")) == {}, "a refusal is not cached")

# ---- generated address ----------------------------------------------------

check(generated_email("555", DOMAIN) == "tg-555@bot-senders.invalid", "the address is derived from the id")
check(generated_email("555", DOMAIN) == generated_email("555", DOMAIN), "and is deterministic")
check(generated_email("556", DOMAIN) != generated_email("555", DOMAIN), "different people, different addresses")
check("ahmad" not in generated_email("555", DOMAIN), "the username never appears in the address")

# ---- roster reading -------------------------------------------------------

with tempfile.TemporaryDirectory() as tmp:
    roster = Path(tmp) / "roster.csv"
    roster.write_text("entity,telegram_username\nA115,@one\nA116,@two\n", encoding="utf-8")
    check(read_roster(roster) == [("A115", "@one"), ("A116", "@two")], "an English header is read")

    arabic = Path(tmp) / "arabic.csv"
    arabic.write_text("الجهة,معرف التلغرام\nA115,@one\n", encoding="utf-8")
    check(read_roster(arabic) == [("A115", "@one")], "the declared Arabic aliases are read")

    wrong = Path(tmp) / "wrong.csv"
    wrong.write_text("branch,handle\nA115,@one\n", encoding="utf-8")
    try:
        read_roster(wrong)
        check(False, "an unrecognised header is refused rather than guessed")
    except ValueError:
        check(True, "an unrecognised header is refused rather than guessed")

# ---- output ---------------------------------------------------------------

with tempfile.TemporaryDirectory() as tmp:
    out = Path(tmp) / "resolved.csv"
    results, _, _ = resolve(
        [("A115", "@ahmad"), ("A116", "@ghost")], {"ahmad": person(777, "Ahmad", "Ali")}
    )
    write_csv(results, out, DOMAIN)

    with out.open(encoding="utf-8-sig", newline="") as handle:
        rows = list(csv.DictReader(handle))

    check(len(rows) == 2, "every row reaches the CSV")
    check(rows[0]["telegram_user_id"] == "777", "the id is written")
    check(rows[0]["generated_email"] == "tg-777@bot-senders.invalid", "the address is written")
    check(rows[0]["display_name"] == "Ahmad Ali", "the name is written")
    check(rows[0]["resolution_status"] == "ok", "a good row says ok")
    check(rows[1]["resolution_status"] == "not_found", "a refused row carries its reason")
    check(rows[1]["generated_email"] == "", "a row with no id gets no address")
    check(rows[0]["telegram_username"] == "@ahmad", "the original spelling is preserved for the report")

# ---- names ----------------------------------------------------------------

check(display_name_of("Ahmad", "Ali", "x") == "Ahmad Ali", "both names join")
check(display_name_of("  Ahmad  ", "", "x") == "Ahmad", "padding is trimmed")
check(display_name_of("", "", "fallback") == "fallback", "the username is the last resort")

# ---------------------------------------------------------------------------

if FAILURES:
    for failure in FAILURES:
        print(f"FAIL  {failure}")
    print(f"\n{len(FAILURES)} failed, {PASSED} passed")
    raise SystemExit(1)

print(f"resolve.py: {PASSED} passed")
