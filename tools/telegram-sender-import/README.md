# Provisioning Telegram senders from a roster

Turns a sheet of `Entity | Telegram Username` into bot-ready senders, without
opening a single Telegram profile by hand.

Two steps, deliberately separate: one talks to Telegram, the other writes to the
database. An external lookup that can rate-limit or hand back a channel where a
person was expected has no business holding a transaction open, and the CSV
between them is something a person reads before anything is written.

---

## Once, on your machine

```bash
pip install -r tools/telegram-sender-import/requirements.txt
cp tools/telegram-sender-import/.env.example tools/telegram-sender-import/.env
```

Fill in `TELEGRAM_API_ID` and `TELEGRAM_API_HASH` from
<https://my.telegram.org> → **API development tools**. These belong to *your*
Telegram account — a bot token cannot look a stranger up by username, so this
signs in as you.

Set `BOT_SENDER_EMAIL_DOMAIN` to the same value the application uses, or the
addresses previewed here will not be the ones the importer derives.

The first run asks for your phone number and the code Telegram sends. Neither is
stored. It writes a session file next to the script, which is **a live login to
your account** — it is gitignored, and it must stay that way.

---

## The roster

`.xlsx` or `.csv`, two columns, headed either way:

| entity | telegram_username |
|---|---|
| A115 | @username_one |
| A116 | @username_two |

Arabic headers work too: `الجهة` and `معرف التلغرام`. Nothing else is accepted —
a column guessed wrongly here becomes an account provisioned wrongly later.

The Classification is **not** a column. It is passed once, at import time.

---

## Step 1 — resolve the identities

```bash
python tools/telegram-sender-import/resolve.py senders.xlsx
```

Writes `resolved.csv`:

```
row, entity, telegram_username, telegram_user_id,
display_name, generated_email, resolution_status, resolution_error
```

* Reads only what the job needs: numeric id, username, first and last name. No
  phone number, no bio, no photo.
* Refuses bots, channels, groups, unoccupied usernames and malformed handles —
  by name, in `resolution_error`, never guessed at.
* Pauses ~1.5s between live lookups. Telegram answers a burst with a
  multi-hour ban, which costs far more than the pause.
* Caches successes in `.cache.json`, so rerunning costs no Telegram calls.
  Refusals are **not** cached: a free username today may be a person tomorrow.

Open the CSV. Every row with a `resolution_status` other than `ok` needs a
decision from you before the next step.

---

## Step 2 — review what the import would do

```bash
php artisan intake:import-bot-senders resolved.csv \
    --classification=89 --actor=you@example.com
```

**This writes nothing.** It prints a row per line:

```
ROW  ENTITY  USERNAME  TELEGRAM ID  NAME       STATUS           REASON
2    A115    @one      111          أحمد علي   ready
3    A116    @two      222          سارة       conflict         telegram_id_on_another_sender

ready 1   existing 0   invalid 0   conflicts 1
```

| status | meaning |
|---|---|
| `ready` | will be created |
| `already_present` | exactly this person, on exactly this branch, already |
| `needs_scope` | they exist but do not hold this branch — see `--extend-existing-scopes` |
| `invalid` | the row cannot be used: unknown entity, bad id, no name |
| `conflict` | the chat or address belongs to somebody else. Nothing will be touched |

The entity is matched **exactly** by name inside the given Classification (only
whitespace and case are folded). A near miss fails, because a wrong branch is
an authorisation handed to the wrong people. `--actor` must be an
administrator; anybody else is refused.

---

## Step 3 — apply

```bash
php artisan intake:import-bot-senders resolved.csv \
    --classification=89 --actor=you@example.com --apply
```

Each row is its own transaction. There is no state in which a user exists
without its allow-list row, or an allow-list row without its grant.

Rerunning is safe: an unchanged row reports `already_present` and nothing moves —
not the name, not the password, not the scopes.

### Adding a branch to somebody who already exists

Refused by default, because widening access is not a decision an import makes on
its own:

```bash
php artisan intake:import-bot-senders resolved.csv \
    --classification=89 --actor=you@example.com --apply --extend-existing-scopes
```

It **adds**. It never removes another branch.

---

## What these accounts are, and are not

They exist for the bot. `SenderIdentityResolver` needs the chat id on the user,
an active allow-list row, and the entity grants — it reads neither a password
nor two-factor enrolment. So there is **no password to set and no TOTP to
enrol**, for any of them.

The address is derived from the numeric Telegram id — `tg-111@<domain>` — and
never from the username, which its owner can change at any time and thereby
detach the account from the human.

That address is not a mailbox. Nothing is sent to it, and the invitation guard
refuses to invite anything inside the bot domain, so it can never be mistaken
for one somebody controls.

`password_set_at` stays null on purpose. It means "this person has set a web
password", and they have not. If one of them later needs the web, invite them
normally with their **real** address.

On the senders page they read **«نشط — بوت فقط»**. That is a finished state, not
a waiting one. The page used to derive its status from `password_set_at` alone
and labelled every one of them «دعوة مُرسَلة» — an invitation nobody had sent
and none was coming. It now reads an actual unaccepted `user_invites` row, so a
sender says «دعوة مُرسَلة» only when a link is genuinely outstanding, and no
resend control appears for an account that was never invited.

The password column holds a random value nobody knows, including the import.
Signing in as one of these accounts means an administrator resetting it
deliberately.

---

## Never commit

`.session*`, `.env`, `.cache.json` and `resolved.csv` are gitignored. The
session file is a live login to your Telegram account and the cache holds real
people's names.

## Tests

```bash
python tools/telegram-sender-import/test_resolve.py
```

Network-free — Telegram is replaced by a dictionary, so the resolver is provable
without an account, a session or a rate limit.
