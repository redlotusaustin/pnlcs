# 1.33.0 — Mail Import Hardening

**Baseline:** `MAIL_IMPORT_AUDIT_2026-12-01.md` (findings 1–5, remediation §8)
**Trigger incident:** ticket #728708 — form lead attributed to `admin@redlotusaustin.com`
instead of `Reply-To: partner@wyzedigital.org`
**Scope decision (user, 2026-12-01):** all of §8 items 1–6, including the ziv site-side change.
**Reply-To policy decision (user):** allowlist of our own relay addresses + a setting flag.

---

## Audit re-verification (done before planning)

All five findings reproduce against the live code. Line numbers in the audit have drifted
slightly; the substance is exact.

| Finding | Audit ref | Actual ref | Verified |
|---|---|---|---|
| 1 parseHeaders injection | `:68-86` | `RawMessageParser.php:71-93`, bug at `:87` | yes — 2/2 repros |
| 2 Reply-To never read | `:29` | `RawMessageParser.php:32` | yes — `grep -rniE 'reply.?to'` still 0 hits |
| 3 self-notification re-entry | `:107` | `TicketMailImportService.php:107` | yes — guard is one `strcasecmp` |
| 4 identity collapse | `:41-51` | `TicketSpamService.php:41-51` | yes |
| 5 X-Spam ignored | — | `isSpam()` takes no headers | yes |

Reproduction output (standalone, parser is dependency-free):

```
incident/Reply-To     from_email=admin@redlotusaustin.com  subject=partnership
inject From           from_email=ceo@bigclient.com         subject=[Ticket #123456] gimme   ← forged
inject Subject        from_email=attacker@evil.test        subject=[Ticket #999999] hijack  ← forged
control/Received x2   from_email=client@example.com        subject=normal question          ← must stay working
```

---

## Design decision that departs from the audit

The audit's §8.2 recommends using `Reply-To` as "the ticket identity" when `From` is one of
our own addresses. Implemented naively that **creates a new escalation path**:

> `From: admin@redlotusaustin.com` (spoofable — the parser never checks DKIM) +
> `Reply-To: ceo@bigclient.com` → allowlist matches → identity becomes `ceo@bigclient.com` →
> `senderMayReply()` accepts the sender into that client's thread.

That would convert finding 2's fix into a second instance of finding 1's impact.

**Therefore: `Reply-To` is attribution-only.**

- `from_email` remains the **authorization** identity — the only thing `senderMayReply()` and
  the existing-thread path ever see.
- the resolved identity (`reply_to` when the policy fires, else `from`) is used **only** for a
  **new** ticket's stored `name`/`email` and the spam rate-limit key.

A spoofed relay `From` + `Reply-To` therefore buys an attacker nothing they don't already
have: opening a guest ticket with an arbitrary claimed address is already possible for anyone
who can mail support@. No new authority is granted.

---

## Stage 1 — `parseHeaders` injection fix (security; do first)

`app/Services/Mail/RawMessageParser.php`

Root cause: on a duplicate header name the code sets `$current = null`; the next folded
continuation line then fails the `$current !== null` unfold guard, falls through to the
`str_contains($line, ':')` branch and becomes a **new header**. First-occurrence-wins means an
injected pseudo-header placed above the real one takes precedence.

Fix, three parts:

1. **A leading-whitespace line is never a header.** Move the continuation check ahead of all
   header parsing and make it unconditional — it no longer requires `$current !== null`. When
   there is no header to append to, the line is discarded. This alone closes both repros.
2. **Keep swallowing a discarded duplicate's folds.** `$current = null` now means "inside a
   header whose value we are dropping", and continuation lines are consumed, not re-parsed.
3. **Validate the field name** against RFC 5322 `ftext` (`[\x21-\x39\x3b-\x7e]+`). Rejects
   names containing spaces, which blocks a related smuggling class.

Applies to MIME sub-part headers too, since `walkPart()` reuses `parseHeaders()`.

Not doing: collecting repeated headers into arrays (audit's optional suggestion). Nothing in
the pipeline reads a repeating header; it would be unused surface.

## Stage 2 — Reply-To policy (the reported bug)

**Parser** — add `reply_to_email`, `reply_to_name`, and `headers` (the full lowercase map, so
stages 3/4 can read what they need without further parser changes) to `parse()`'s return.

**New** `app/Services/Mail/SenderIdentityResolver.php` — one small pure-ish class:

```
resolve(array $mail): array{email,name,used_reply_to}
```

Fires only when **all** hold:
- `Setting::get('TicketMailHonorReplyTo', 0)` is truthy;
- `reply_to_email` is non-empty, a valid address, and differs from `from_email`;
- `from_email` matches `Setting::get('TicketMailReplyToRelays', '')` — newline/comma separated,
  each entry a full address (`admin@redlotusaustin.com`) or a domain (`redlotusaustin.com`,
  `@redlotusaustin.com`), matched case-insensitively.

**Importer** — use the resolved identity for `name`/`email` on `createTicket()` and for the
`isSpam()` key. `senderMayReply()` and the thread path keep `from_email`. Log the resolved
address so `ticket_mail_logs` shows who the lead actually was.

**Settings UI** — two fields on the existing `admin.config.ticket-spam` screen (checkbox +
textarea), wired through `ConfigController::ticketSpam()` / `updateTicketSpam()`.

## Stage 3 — honor our own MX spam verdict

`TicketSpamService::isFlaggedByMx(array $headers): bool` — `X-Spam-Flag: YES`,
`X-Spam-Status: Yes…`, or `X-Rspamd-Action` in {reject, add header, rewrite subject,
soft reject}. Gated by `Setting::get('TicketMailHonorSpamHeaders', 1)` (default **on**).

Called on the **new-ticket path only**, beside the existing `isSpam()`, logged as
`rejected_mx_spam`. Deliberately not on the reply path: a reply already requires
`senderMayReply()` (a known client), so the false-positive cost of dropping a real client's
reply outweighs the benefit.

Would have blocked the incident message (score 6.20, `add header`).

## Stage 4 — widen the loop guard

Our ticket mail already carries a deterministic `Message-ID`:
`<ticket-NNNNNN-rN@host>` (`TicketMailReferences::messageIdFor()`). That is an exact,
zero-cost self-signal.

- `TicketMailReferences::isOwnMessageId(?string): bool` — matches the pattern **and** the host
  from `config('app.url')`.
- `SetTicketMailMessageId` also stamps `X-PNLCS-Ticket-Mail: 1`, for relays that rewrite
  Message-ID.
- Loop guard at `TicketMailImportService:107` additionally skips on either signal, plus
  `import_username` equality.

**Must not** blanket-skip our own domain: the contact form legitimately sends
`From: admin@redlotusaustin.com`, and dropping that would discard every form lead and undo
stage 2.

## Stage 5 — tests (`tests/` does not exist yet)

`pestphp/pest ^4.4` is in `require-dev` but not installed (`vendor/bin` has no pest/phpunit).
Stand up `phpunit.xml`, `tests/Pest.php`, `tests/TestCase.php`.

`tests/Unit/Mail/RawMessageParserTest.php` — the two §4 repros, the §3 incident header shape,
the repeated-`Received` control, a leading-fold-with-no-header-above case, invalid field names,
and MIME sub-part regression.
`tests/Unit/Mail/SenderIdentityResolverTest.php` — allowlist hit/miss, flag off, Reply-To
equal to From, malformed Reply-To, domain vs address entries.
`tests/Unit/Mail/MxSpamHeadersTest.php` — each flagged header form plus the clean case.

## Stage 6 — ziv site-side (live production server)

The redlotusaustin.com contact form sends `From: admin@redlotusaustin.com` via PHPMailer and is
scored `FORGED_SENDER(0.30)` by our own rspamd. Give it a dedicated sender
(`form@redlotusaustin.com`) whose envelope and header From agree, and add it to
`TicketMailReplyToRelays`.

**Investigate read-only first, present the exact diff, apply only on confirmation.** This
touches live mail on ziv (SSH port 1157) and is out of band from the repo change.

---

## Risk areas

- Stage 1 changes the parser every imported message flows through — the repeated-`Received`
  control test is the guard against over-correcting into dropped legitimate headers.
- Stage 3 defaults **on** and can drop mail. It is logged to `ticket_mail_logs`, and
  `TicketMailHonorSpamHeaders=0` disables it.
- Stage 2 is inert until an operator fills the allowlist and enables the flag, so it cannot
  regress current behavior on upgrade.

---

## Status — 2026-12-01

| Stage | State | Notes |
|---|---|---|
| 1 parseHeaders fix | **done** | verified by negative control (see below) |
| 2 Reply-To policy | **done** | inert until an operator sets the flag + allowlist |
| 3 MX spam gate | **done** | default on, new-ticket path only |
| 4 loop guard | **done** | Message-ID + `X-PNLCS-Ticket-Mail` + department addresses |
| 5 tests | **done** | 40 passing (9 Unit, 31 Feature) |
| 6 ziv site-side | **done** | form sends as `contact@redlotusaustin.com`, envelope aligned |

### Stage 3 amendment — relayed mail is exempt from the MX verdict

Found while doing stage 6, and it reverses part of stage 3. rspamd's `SPOOF_REPLYTO`
(`/usr/share/rspamd/rules/misc.lua:629`) stands down only when the header `From` address equals
the `To` address — its explicit "common case for Web Contact forms" carve-out. A form mailing
`support@` from any other address can never satisfy that, so **every** genuine relayed lead
scores ≥ 6.00 against a 5.00 threshold, permanently, whatever sender we choose.

The incident message's 6.20 was almost entirely structural: `SPOOF_REPLYTO` 6.00 +
`FORGED_SENDER` 0.30, with the remaining content scoring −0.10. Honoring that verdict for an
allowlisted relay would therefore reject genuine leads rather than spam.

So the MX gate is skipped when `SenderIdentityResolver` resolved through a configured relay
(`! $sender['used_reply_to']`). Keyword and rate-limit filters still apply to relayed mail —
there is a test for each. Non-relay mail is unaffected.

### Stage 6 as built (ziv, applied 2026-12-01)

Root cause was **not** the theme. `assets/themes/redlotus/functions.php:36-47` filters
`wp_mail_from` to `support@redlotusaustin.com`, but WPForms adds its own `wp_mail_from` filter
at send time — later, at the same priority 10 — so WPForms wins. Verified empirically.

The real source was WPForms form **114** ("Contact Us"):
`settings.notifications.1.sender_address = '{admin_email}'` → `admin@redlotusaustin.com`.

Changes:
1. form 114 `sender_address` → `contact@redlotusaustin.com` (one field; verified by normalized
   JSON diff. Backup: `/root/form-sender-backup/form-114.json` on ziv).
2. New must-use plugin `assets/mu-plugins/redlotus-envelope-sender.php` sets
   `$phpmailer->Sender` to the header `From` for `@redlotusaustin.com` senders only, so
   sendmail gets `-f` and the envelope stops being `redlotus@ziv.redlot.us`. Confirmed loaded
   (`wp plugin list --status=must-use`) and confirmed aligning (`ENVELOPE == HEADER_FROM`).

Form **686** deliberately left alone: its `To` is also `{admin_email}`, so `From == To` keeps
it inside rspamd's carve-out, and it never reaches the ticket system. Changing it would *start*
firing `SPOOF_REPLYTO`.

No SMTP is involved anywhere — no SMTP constants, no SMTP plugin, no WPForms mailer override,
and Postfix has no relayhost. `mail()` → sendmail → Postfix → direct MX. The sender address
needs no mailbox or credentials to send; DKIM signs at domain level (`d=redlotusaustin.com`,
selector 202406) and `redlotusaustin.com`'s SPF already authorises ziv (`ip4:142.93.181.40`),
so the new sender gets `spf=pass` and `dmarc=pass`.

**Recommended follow-up:** create `contact@redlotusaustin.com` in Google Workspace as an alias
or group onto `support@`. Not needed to send, but without it a bounce, or a reply sent to the
header `From` instead of `Reply-To`, goes nowhere.

**Revert:** `wp post update 114 /root/form-sender-backup/form-114.json` and delete the
mu-plugin.

**Negative control.** Reintroducing the one-line vulnerability (restoring the
`$current !== null &&` guard on the continuation branch) fails exactly three tests — both
parser injection cases and the pipeline-level forged-From case — and restoring the fix returns
all 38 to green. The tests detect the actual defect rather than merely passing alongside it.

Test harness notes:
- `tests/Unit` is plain PHPUnit and runs on the host.
- `tests/Feature` needs the real migrated schema in `pnlcs_test` on ddev's mariadb — the
  migration set does not apply to sqlite (fails at `dynamic_translations`), and the host CLI
  PHP has no `pdo_sqlite` anyway. Run with `ddev exec ./vendor/bin/pest`.
- `composer install` was run to install `require-dev` (pest was in the lock but not in
  `vendor/bin`).

Pint: clean on every file this change created or that was clean at HEAD.
`RawMessageParser.php` and `TicketSpamService.php` had pre-existing pint deviations at HEAD
(aligned `=>`, `' ' . ` concat, `!foo`) and were deliberately left unreformatted to keep the
diff reviewable; added lines match each file's local style.

### Operator action required to activate stage 2

Settings → Ticket Spam Filter → Mail Import:
1. tick **Attribute relayed mail to its Reply-To address**;
2. add `contact@redlotusaustin.com` to **Trusted Relay Addresses** (the sender stage 6 switched
   the form to).

Both are required: the relay allowlist is also what exempts form leads from the MX spam
verdict, so until it is filled a relayed lead is both mis-attributed *and* liable to be
rejected as spam by the stage 3 gate.

Until both are set, form leads keep landing under the relay address — the fix is deliberately
opt-in so an upgrade cannot silently change attribution.

### English-only strings

The seven new `ticket_spam.*` keys were added to `lang/en/admin.php` only. The other 29
locales fall back; translating them was not in scope.

## Out of scope

Ticket #728708 itself (audit §9) needs a human decision — guest ticket, wrong stored reply
address, scored 6.20 by our own filter. Flagged to the user, not actioned here.
