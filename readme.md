# Groddle Afternoon site

The website for [Groddle Afternoon](https://github.com/TinyBitAdventures/groddle-afternoon), a
fresh take on Tiny Speck's Glitch, live at [groddleafternoon.com](https://groddleafternoon.com).

It is a theme for [Minn](https://github.com/austinginder/minn-engine), a PHP engine that speaks
WordPress's contracts, and the theme carries its own Minn extension. Together they:

- serve the built game and its pages beside the site's own content (`/`, `/play/`, `/compare/`
  and the other folders of the game build),
- draw the pages written in Minn Admin: the Notes blog, the restoration report, Musicblocks and
  Street music, with blocks for their structured parts,
- let players make an account and sign in from the game itself, by email (no username, no admin sign-in page),
- keep multiplayer saves and solo save backups,
- sign the tickets the [realtime server](https://github.com/TinyBitAdventures/groddle-afternoon-server)
  checks when a multiplayer game connects.

## What is in it

| Path | What it is |
|---|---|
| `minn.json` | The manifest: the extension class, its blocks and the tables it needs |
| `theme.json`, `style.css`, `templates/`, `parts/` | The block theme: notes, pages, the full-width `page-wide` template, header and footer |
| `blocks/` | The site's blocks (`groddle/*`), each a `block.json` drawn in PHP and edited with forms in Minn Admin |
| `marks/` | Icons the note cards use |
| `src/` | The extension: plain PHP that uses only Minn's own classes, no WordPress functions |

The extension's main pieces:

| Class | What it does |
|---|---|
| `Extension` | Registers everything below with Minn |
| `StaticPages`, `StaticRoot` | Answer the game build's folder pages; a published Minn page at the same path wins |
| `Blocks`, `Restoration`, `Musicblocks`, `StreetMusic` | Draw the blocks, reading the JSON files the game build writes |
| `SiteNav` | The header menu, drawn from the site's Navigation menu |
| `PlayerAccount` | The game's own sign-up, sign-in, sign-out and password reset, by email, through Minn's accounts seam (`$minn->accounts()`) |
| `Player`, `MultiplayerSave`, `SoloBackups`, `Buddies` | The `groddle/v1` REST routes for players |
| `PlayerMail` | The emails players get, as HTML in the site's look, from "Groddle Afternoon" (the `groddle_mail_from` option names the address, else `noreply@` the site's host) |
| `RealtimeTicket` | Signs a one-use, 60-second ticket for the realtime server |
| `Tickets`, `AdminTickets`, `TicketStore` | Bug reports as threads: the player's Reports sheet in the game, and the Reports tab of the administrators' console at `/console/`. A reply from an administrator emails the player (`PlayerMail`), unless they tick Don't email: then it is a note the player sees only in the game |
| `ReportPicture`, `TicketPictures` | The picture of the game a bug report may carry: checked (a JPEG from its bytes, at most 1280x1280 and 300 KiB, written again by GD so no metadata stays) and served at `/report-pictures/<report>` only to its player and the administrators |
| `TicketMigration` | Brings the bug reports from before tickets (private `groddle_feedback` posts) in as tickets, once |

### REST routes

All under `/wp-json/groddle/v1/`. The ones for signed-in players check the REST nonce.

| Route | What it does |
|---|---|
| `POST players` | A new player: email, password (8 or more characters) and a character name (2 to 19 letters, numbers, spaces, `-` or `_`, unique), then signed straight in. The account is a subscriber whose username is made up (`player-<hex>`) and never shown; the character name is its display name |
| `POST session`, `DELETE session` | Sign in by email (optionally remembered for two weeks), sign out |
| `POST password-reset` | Mails a reset link back into the game (`/play/online/#reset=<key>&login=<login>`); the answer is the same whether or not the email has an account |
| `POST password-reset/confirm` | The new password from that link (key, login), then signed straight in |
| `PUT account/password` | A signed-in player's new password, with the current one (signed in again here, signed out everywhere else); the account's address is told in the site's look |
| `PUT account/email`, `POST account/email/confirm` | A new sign-in email, with the current password: a link goes to the NEW address (`/play/online/#email=<token>`, one use, a day) and the account keeps its old email until the link is opened. Then the new address is saved, the login's other sessions end and the old address is told |
| `GET me` | Who is signed in (or nobody) |
| `GET save`, `PUT save` | The multiplayer character's save, with a version check so two windows never overwrite each other |
| `GET backups`, `GET/PUT/DELETE backups/{slot}` | Three slots to back up a solo save to the account |
| `POST realtime` | A ticket for the realtime server |
| `GET players/{id}/page` | Whether that character's page opens for you, and its address: `{listed, url}`, always 200, under the page's own rule (from level 5, or your own; never a suspended or retired one). The game's Open Profile Page asks this rather than fetching the page |
| `GET/POST buddies`, `DELETE buddies/{id}` | Your buddies (online through the realtime server), who added you, and adding or removing one (1,000 at most, one Buddies group, as in the original) |
| `POST buddies/ignores`, `DELETE buddies/ignores/{id}` | Blocking a player and un-blocking them |
| `POST players/{id}/report` | Reporting another player (G872), with an optional note: a ticket in the reporter's Reports and the console's Reports tab, marked Player report, carrying the public chat the reporter could see in the last 30 minutes, asked of the realtime server (`report_lines`): street, Global, Live Help, Trade and party lines, never IMs or group chat (`groddle_player_reports`). 5 a day from one login, one report of the same player an hour, and the bug reports' limits |
| `GET tickets`, `GET tickets/unread`, `GET tickets/{id}` | Your bug reports (status open, answered or closed, and whether an administrator replied since you looked), the count of unread replies, and one thread (which marks it read). Only ever your own: anyone else's answers 404 |
| `POST tickets` (also `POST feedback`) | A new bug report: the message (at most 2,000 characters), what the game knew (street, place, build, page, browser, screen, the last errors) and, when the player leaves it ticked, a picture of the game (a base64 JPEG); 3 in 10 minutes and 50 a day |
| `POST tickets/{id}/messages`, `POST tickets/{id}/close` | A reply (it opens a closed report again) and closing your own report |
| `GET admin/tickets`, `GET admin/tickets/{id}`, `POST admin/tickets/{id}/reply\|close\|reopen`, `POST admin/tickets/migrate` | The console's Reports tab, `manage_options` only, each action in the console's activity log |
| `POST tickets/{id}/messages/{message}/reactions`, `POST admin/tickets/{id}/messages/{message}/reactions` | One of the chat's reactions (data/reactions.json) on or off a report message: the player on any message of their own report, an administrator on any (`groddle_ticket_message_reactions`, TicketReactions). No email, and the report's status and news stay as they were |

A login (an email and a password) may have up to 3 characters, each its own account: `groddle_character_logins`
ties an extra character to its login (a character with no row is its own login), and `GET/POST characters`,
`POST characters/{id}/play|retire|restore` are the player's own (src/CharacterRoutes.php). Bans, silences and
community stops cover the whole login; a retired character keeps its place among the 3 until its 30 day name
hold ends; only administrators and the mod API see who shares one. An administrator's
rename (`POST admin/players/{id}/rename`) keeps the old `/players/` address in `groddle_player_renames` for a 301.

The tables are declared in `minn.json`: `groddle_players` (each player's character name, unique),
`groddle_mp_saves`, `groddle_solo_backups`, `groddle_buddies` and `groddle_ignores` (with the site's
table prefix). Each buddies answer carries a list signed with the realtime secret, which the server
watches for who is online; an add also carries a one-use proof that tells the other player.
Bug reports are `groddle_tickets` (one row a report: its player, status, subject, when each side last
read it, what the game knew), `groddle_ticket_messages` (the thread, oldest first) and
`groddle_ticket_pictures` (a report's picture, one row a report, kept in the database rather than under
uploads because the web server serves uploads to anyone), and `groddle_message_pictures` (the other pictures
a message carries, up to four a message by position: a reply's, and a new report's after its own; served at
`/report-pictures/<report>/<message>/<n>`, `/report-pictures/<report>/<message>` being the first). G791's
`groddle_ticket_message_pictures` (one a reply, never released) is copied in once with
`wp eval-file wp-content/themes/groddle/bin/message-pictures.php`.

**Bringing in the old bug reports** (once, after the release that adds tickets; safe to run again, the
posts stay, nobody is emailed): the console's Reports tab offers "Bring in old reports" while any are
left, or from the webroot:

    wp eval-file wp-content/themes/groddle/bin/migrate-bug-reports.php dry-run
    wp eval-file wp-content/themes/groddle/bin/migrate-bug-reports.php

### Supporting with Stripe

Players can support the game one time or monthly through Stripe Checkout, Stripe's own page (no card field is
ever on ours). It is off until an administrator saves a Stripe key pair in the console (Contribute tab, Stripe
panel) and turns the switch on. The panel keeps a test set and a live set of keys and chooses the mode: test by
default, live only once the live publishable key, secret key and webhook signing secret are saved. A key of the
other mode is refused. In live mode only live payments reach the Contribute ledger and get our emails; a test
payment still settles its own support. While the active mode's keys are saved and the switch is on, the Contribute page's
Support opens `/contribute/support/` instead of GitHub Sponsors (still offered there). Support is voluntary, buys
nothing in the game and is never called a donation or gift: Groddle Afternoon is a project of Anchor Development
LLC, a for-profit company, so payments are not tax-deductible (Austin 2026-12-06). Checkout's button says Pay (Subscribe for a monthly one).

| Class | What it does |
|---|---|
| `StripeKeys` | The publishable key, secret key and webhook signing secret for test and for live, and the active mode, in one option; the two secrets sealed at rest with a key derived from wp-config.php's `SECURE_AUTH_KEY` (or `GRODDLE_SECRETS_KEY`), never sent back to a browser |
| `StripeApi` | The few Stripe calls (balance, Checkout Sessions, Customer Portal sessions), through the client handed in |
| `Supports` | The amounts (checked on the server), the Checkout params (`price_data`, nothing to set up in Stripe first), the tables `groddle_supports`, `groddle_support_payments`, `groddle_stripe_events`, and the settling; each payment added to the Contribute ledger |
| `DonatePages` | `/contribute/support/` (the chooser and Your support), `checkout/`, `thanks/`, `cancelled/`, `manage/` (a Customer Portal session) |
| `StripeWebhook` | `POST /wp-json/groddle/v1/stripe/webhook`: Stripe's events, signature checked against the signing secret of the event's own mode (test or live), each event once |
| `AdminStripe` | The console's `admin/stripe` routes (administrators only): the mode, both sets of keys, Test connection, settings, recent supports |

Locally, `stripe listen --forward-to https://groddle.localhost/wp-json/groddle/v1/stripe/webhook` forwards test
events; without a webhook a payment still settles when the supporter lands on the thanks page.

## Install

1. Set up a Minn site (see [minn-engine](https://github.com/austinginder/minn-engine)).
2. Put this repo in the site's `wp-content/themes/groddle` and make Groddle the active theme.
3. Build the game ([groddle-afternoon](https://github.com/TinyBitAdventures/groddle-afternoon),
   its `public/` folder) into a folder beside the webroot, for example `game/`, and set the
   `groddle_static_root` option to it (absolute, or relative to the webroot: `../game`). Without the
   option the webroot itself is used.
4. Let the web server find the game's files too. Folder pages go through Minn, but files (scripts,
   images, sound) are served straight from disk: link each top-level entry of the build into the
   webroot (`ln -s ../game/assets assets`, and so on), never over Minn's own files.
5. For multiplayer, put the shared secret in `realtime.secret` beside the webroot (or set the
   `GRODDLE_REALTIME_SECRET` constant, or name the file with the `groddle_realtime_secret_file`
   option), run the realtime server with the same secret, and pass `/ws` to it. Without a secret
   the ticket route answers 503 and the game plays on without other players.
   When the realtime server runs on another host than the site (a site on managed WordPress hosting
   that cannot pass `/ws` on), set its address in `wp-config.php`:
   `define( 'GRODDLE_REALTIME_URL', 'wss://play.example.com/ws' );`. Each ticket then carries it as
   `url` and the game connects there; run that server with the site's host in `-origins`.

The pages that hold words (the restoration report, Musicblocks, Street music, the Notes) are
created once by scripts in the game repo (`tools/*/to-minn.mjs`) and edited in Minn Admin after
that.

## Licence

MIT, see [LICENSE](LICENSE). The art the site shows is Tiny Speck's public-domain (CC0) release of
Glitch. Groddle Afternoon is a fan project, not affiliated with or endorsed by Tiny Speck or Slack,
and it does not use the Glitch name or logo.
