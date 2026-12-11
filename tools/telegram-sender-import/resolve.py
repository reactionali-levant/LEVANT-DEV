"""Resolve a roster of Telegram usernames into stable numeric identities.

The only thing here that talks to Telegram. It reads a spreadsheet of
``Entity | Telegram Username`` and writes a CSV the Laravel importer reviews and
applies, so an external lookup that can rate-limit, time out, or hand back a
channel where a person was expected never holds a database transaction open.

    python tools/telegram-sender-import/resolve.py senders.xlsx
    php artisan intake:import-bot-senders resolved.csv --classification=89 --actor=you@example.com

Identity is the numeric user id, never the @username: a username belongs to its
owner and can be changed at any time, which would silently detach an account
from the human behind it. The username is carried through only so a human can
recognise a row in the report.

This uses a USER session, not a bot token — a bot cannot look a stranger up by
username. The session file, the API credentials and the cache stay out of git;
none of them is ever printed.

Only what the task needs is read: numeric id, username, first and last name.
No phone number, no bio, no photo, no anything else.
"""

from __future__ import annotations

import argparse
import asyncio
import csv
import json
import os
import re
import sys
import time
from dataclasses import dataclass, field
from pathlib import Path
from typing import Iterable, Protocol

# The columns a roster must have, in English or in the Arabic the owner's sheet
# uses. Declared aliases only — nothing is fuzzy-matched, because a column
# guessed wrongly here becomes an account provisioned wrongly later.
ENTITY_HEADERS = {"entity", "الجهة"}
USERNAME_HEADERS = {"telegram_username", "username", "معرف التلغرام", "معرف التليجرام"}

OUTPUT_COLUMNS = [
    "row",
    "entity",
    "telegram_username",
    "telegram_user_id",
    "display_name",
    "generated_email",
    "resolution_status",
    "resolution_error",
]

# Conservative on purpose. Telegram rate-limits username resolution harshly and
# answers a burst with a multi-hour FloodWait, which costs far more than the
# pause does. A roster of thirty takes under a minute at this rate.
DEFAULT_DELAY_SECONDS = 1.5

USERNAME_RE = re.compile(r"^[A-Za-z][A-Za-z0-9_]{3,31}$")


@dataclass
class Resolution:
    """One row's outcome. `status` is `ok` or a machine-readable refusal."""

    row: int
    entity: str
    username: str
    user_id: str = ""
    display_name: str = ""
    status: str = "ok"
    error: str = ""


@dataclass
class Cache:
    """Successful lookups only, so a rerun costs no Telegram calls.

    Refusals are never cached: a username that was free yesterday may be a real
    person today, and a stale "not found" would be indistinguishable from one
    that was just checked.
    """

    path: Path
    data: dict[str, dict[str, str]] = field(default_factory=dict)

    def load(self) -> "Cache":
        if self.path.is_file():
            try:
                self.data = json.loads(self.path.read_text(encoding="utf-8"))
            except (json.JSONDecodeError, OSError):
                self.data = {}
        return self

    def get(self, username: str) -> dict[str, str] | None:
        return self.data.get(username.lower())

    def put(self, username: str, record: dict[str, str]) -> None:
        self.data[username.lower()] = record

    def save(self) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        self.path.write_text(
            json.dumps(self.data, ensure_ascii=False, indent=2), encoding="utf-8"
        )


class Directory(Protocol):
    """What resolution needs from Telegram, so tests can supply it directly."""

    def lookup(self, username: str) -> dict[str, object]:
        """Return {id, username, first_name, last_name, is_bot, kind} or raise LookupError."""


def normalize_username(raw: str) -> str:
    """Trim, drop a leading @, and drop a t.me prefix.

    Case is preserved for reporting; comparison and caching lower it, because
    Telegram treats usernames case-insensitively.
    """
    value = (raw or "").strip()
    for prefix in ("https://t.me/", "http://t.me/", "t.me/", "@"):
        if value.lower().startswith(prefix.lower()):
            value = value[len(prefix) :]
            break
    return value.strip()


def display_name_of(first: str, last: str, username: str) -> str:
    """A person's name as the operator would read it on screen."""
    full = " ".join(part for part in ((first or "").strip(), (last or "").strip()) if part)
    return full or (username or "").strip()


def generated_email(user_id: str, domain: str) -> str:
    """The same deterministic address the importer derives. Never from a username."""
    return f"tg-{str(user_id).strip()}@{domain}".lower()


def read_roster(path: Path) -> list[tuple[str, str]]:
    """The (entity, username) pairs in a .xlsx or .csv roster."""
    if path.suffix.lower() in {".xlsx", ".xlsm"}:
        rows = _read_workbook(path)
    else:
        with path.open("r", encoding="utf-8-sig", newline="") as handle:
            rows = [list(row) for row in csv.reader(handle)]

    if not rows:
        raise ValueError("the roster is empty")

    header = [str(cell or "").strip().lower() for cell in rows[0]]
    entity_at = _column_index(header, ENTITY_HEADERS, "entity")
    username_at = _column_index(header, USERNAME_HEADERS, "telegram_username")

    pairs: list[tuple[str, str]] = []
    for row in rows[1:]:
        entity = str(row[entity_at] or "").strip() if entity_at < len(row) else ""
        username = str(row[username_at] or "").strip() if username_at < len(row) else ""
        if not entity and not username:
            continue
        pairs.append((entity, username))
    return pairs


def _read_workbook(path: Path) -> list[list[object]]:
    try:
        from openpyxl import load_workbook
    except ImportError as exc:  # pragma: no cover - dependency guidance
        raise SystemExit(
            "Reading .xlsx needs openpyxl: pip install -r "
            "tools/telegram-sender-import/requirements.txt"
        ) from exc

    workbook = load_workbook(path, read_only=True, data_only=True)
    return [list(row) for row in workbook[workbook.sheetnames[0]].iter_rows(values_only=True)]


def _column_index(header: list[str], accepted: set[str], label: str) -> int:
    for index, name in enumerate(header):
        if name in accepted:
            return index
    raise ValueError(
        f"the roster has no '{label}' column. Accepted headers: {', '.join(sorted(accepted))}"
    )


def resolve_all(
    pairs: Iterable[tuple[str, str]],
    directory: Directory,
    cache: Cache,
    domain: str,
    delay: float = DEFAULT_DELAY_SECONDS,
    sleep=time.sleep,
) -> list[Resolution]:
    """Resolve every row, reusing the cache and pausing between live lookups."""
    results: list[Resolution] = []
    seen: dict[str, int] = {}

    for offset, (entity, raw_username) in enumerate(pairs):
        row = offset + 2  # 1-based, past the header
        username = normalize_username(raw_username)
        outcome = Resolution(row=row, entity=entity, username=raw_username.strip())

        if not entity:
            outcome.status, outcome.error = "invalid", "entity_missing"
            results.append(outcome)
            continue
        if not username:
            outcome.status, outcome.error = "invalid", "username_missing"
            results.append(outcome)
            continue
        if not USERNAME_RE.match(username):
            outcome.status, outcome.error = "invalid", "username_malformed"
            results.append(outcome)
            continue

        key = username.lower()
        if key in seen:
            outcome.status, outcome.error = "duplicate", f"already on row {seen[key]}"
            results.append(outcome)
            continue
        seen[key] = row

        record = cache.get(username)
        if record is None:
            try:
                fetched = directory.lookup(username)
            except LookupError as exc:
                outcome.status, outcome.error = "not_found", str(exc) or "not_found"
                results.append(outcome)
                sleep(delay)
                continue

            refusal = _refuse(fetched)
            if refusal is not None:
                outcome.status, outcome.error = refusal
                results.append(outcome)
                sleep(delay)
                continue

            record = {
                "id": str(fetched.get("id", "")),
                "username": str(fetched.get("username") or username),
                "display_name": display_name_of(
                    str(fetched.get("first_name") or ""),
                    str(fetched.get("last_name") or ""),
                    username,
                ),
            }
            cache.put(username, record)
            sleep(delay)

        if not record.get("id"):
            outcome.status, outcome.error = "not_found", "no_numeric_id"
            results.append(outcome)
            continue

        outcome.user_id = record["id"]
        outcome.display_name = record.get("display_name") or username
        results.append(outcome)

    return results


def _refuse(fetched: dict[str, object]) -> tuple[str, str] | None:
    """Anything that is not a human account. Never guessed at."""
    if fetched.get("is_bot"):
        return "invalid", "is_a_bot"
    kind = str(fetched.get("kind") or "user").lower()
    if kind in {"channel", "chat", "group", "supergroup"}:
        return "invalid", f"is_a_{kind}"
    if not fetched.get("id"):
        return "not_found", "no_numeric_id"
    return None


def write_csv(results: list[Resolution], out: Path, domain: str) -> None:
    out.parent.mkdir(parents=True, exist_ok=True)
    with out.open("w", encoding="utf-8-sig", newline="") as handle:
        writer = csv.writer(handle)
        writer.writerow(OUTPUT_COLUMNS)
        for item in results:
            writer.writerow(
                [
                    item.row,
                    item.entity,
                    item.username,
                    item.user_id,
                    item.display_name,
                    generated_email(item.user_id, domain) if item.user_id else "",
                    item.status,
                    item.error,
                ]
            )


class TelethonDirectory:
    """The live lookup. Imported lazily so the tests never need Telethon."""

    def __init__(self, api_id: int, api_hash: str, session: Path) -> None:
        from telethon.sync import TelegramClient

        self._client = TelegramClient(str(session), api_id, api_hash)
        self._client.connect()
        if not self._client.is_user_authorized():
            # Interactive on the first run only: Telegram asks for the phone
            # and the code it sends. Neither is stored by this script, and the
            # session file it writes is gitignored.
            self._client.start()

    def lookup(self, username: str) -> dict[str, object]:
        from telethon.errors import FloodWaitError, UsernameInvalidError, UsernameNotOccupiedError
        from telethon.tl.types import Channel, Chat, User as TgUser

        try:
            entity = self._client.get_entity(username)
        except (UsernameNotOccupiedError, UsernameInvalidError, ValueError) as exc:
            raise LookupError("not_found") from exc
        except FloodWaitError as exc:
            # Surfaced rather than swallowed: continuing would earn a longer ban.
            raise SystemExit(
                f"Telegram asked us to wait {exc.seconds}s. Stopping; the cache keeps "
                "everything resolved so far, so rerunning resumes where this left off."
            ) from exc

        if isinstance(entity, (Channel, Chat)):
            return {"kind": "channel" if isinstance(entity, Channel) else "chat"}
        if not isinstance(entity, TgUser):
            return {"kind": "unknown"}

        return {
            "kind": "user",
            "id": entity.id,
            "username": entity.username,
            "first_name": entity.first_name,
            "last_name": entity.last_name,
            "is_bot": bool(entity.bot),
        }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("roster", type=Path, help="the .xlsx or .csv roster")
    parser.add_argument("--out", type=Path, default=Path("resolved.csv"))
    parser.add_argument("--cache", type=Path, default=Path("tools/telegram-sender-import/.cache.json"))
    parser.add_argument("--session", type=Path, default=Path("tools/telegram-sender-import/.session"))
    parser.add_argument("--delay", type=float, default=DEFAULT_DELAY_SECONDS)
    args = parser.parse_args(argv)

    domain = os.environ.get("BOT_SENDER_EMAIL_DOMAIN", "bot-senders.invalid")
    api_id = os.environ.get("TELEGRAM_API_ID", "")
    api_hash = os.environ.get("TELEGRAM_API_HASH", "")
    if not api_id or not api_hash:
        print(
            "Set TELEGRAM_API_ID and TELEGRAM_API_HASH first — see "
            "tools/telegram-sender-import/.env.example",
            file=sys.stderr,
        )
        return 1

    pairs = read_roster(args.roster)
    cache = Cache(args.cache).load()
    # Credentials are read and handed straight to the client. They are never
    # echoed, logged or written anywhere by this script.
    directory = TelethonDirectory(int(api_id), api_hash, args.session)

    results = resolve_all(pairs, directory, cache, domain, delay=args.delay)
    cache.save()
    write_csv(results, args.out, domain)

    ok = sum(1 for r in results if r.status == "ok")
    print(f"resolved {ok}/{len(results)} -> {args.out}")
    for item in results:
        if item.status != "ok":
            print(f"  row {item.row}: {item.username or '(blank)'} -> {item.status} ({item.error})")

    return 0 if ok == len(results) else 1


if __name__ == "__main__":  # pragma: no cover
    raise SystemExit(main())
