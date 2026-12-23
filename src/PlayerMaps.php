<?php

declare(strict_types=1);

namespace Groddle\Minn;

use Minn\Auth\Capabilities;
use Minn\Db;
use Minn\Extension\Seams;
use Minn\Http\Access;
use Minn\Http\Method;
use Minn\Http\Policy;
use Minn\Http\Request;
use Minn\Http\Response;
use Minn\Http\Route;
use Minn\RestError;

/**
 * Community maps, phase A (research/coverage/community-maps-plan-2026-11-29.md sections 2 and 4)
 * and A+ (players' own art and sharing with testers, scratchpad maps-art-share.md): the private map
 * maker. A player makes their own maps with the level builder's editor (MapsPages, /maps/make/),
 * brings their own art into them, plays them in solo and may share one with the other testers;
 * nothing is public yet. The drafts are the level builder's (BuilderStore, BuilderOps), each with
 * its owner, under groddle/v1/maps/, the session's (the cookie with its REST nonce), never a
 * builder key:
 *
 *   GET  maps/me                          {"enabled","allowed","reason","drafts":[Draft],"maxDrafts","limits","hubId"}
 *   GET  maps/drafts                      {"drafts":[Draft],"maxDrafts"}  the caller's own, not archived
 *   POST maps/drafts {title, fork?}       201 the zone (rev 1), its id made here: m<user id>-<6 hex>;
 *                                         fork: a shipped street's tsid, copied in (MapFork) and named
 *                                         in basedOn (422 maps_fork_too_big past the limits); 429
 *                                         maps_quota past maxDrafts. A template street is the
 *                                         editor's to add (street.add, js/builder/templates.js
 *                                         newStreetOps); a `template` field here is not read
 *   GET  maps/drafts/{id}                 the zone; ETag "<rev>"; If-None-Match "<rev>" answers 304
 *   POST maps/drafts/{id}/ops {ops,note}  If-Match → {"rev","changed"}, as admin/builder's ops: 428
 *                                         builder_rev_required, 409 builder_rev_conflict {rev}, 413,
 *                                         422 builder_invalid {op, reason}; and 403 maps_op_not_allowed {op, reason}
 *   POST maps/drafts/{id}/archive         {"id","state":"archived"}; archiving unshares
 *   GET  maps/drafts/{id}/play            AdminBuilder::bundle's shape, edits always empty, art the
 *                                         map's own uploads it names: name => {sha256, url} (url is
 *                                         /maps-art/<id>/<sha256>, below; art a moderator removed is
 *                                         left out, so the game draws its missing-art fallback);
 *                                         draft also has basedOn, shared, mine (the caller owns it),
 *                                         author {id, name} and vote ({votes} + MapVotes' Mine, or null
 *                                         for a map not listed or a keyed fetch). The owner's map
 *                                         (while the gate lets them make maps), or anyone's look at
 *                                         a shared map whose owner the gate still allows: any
 *                                         signed-in player and guests too, no tester needed (Austin
 *                                         2026-11-29, votes; play only: never the zone, ops or
 *                                         revisions). Loading a shared map's bundle with a player's
 *                                         own session records their play (MapVotes::recordPlay), which
 *                                         lets them vote on it (js/builder/draft-play.js ?mapdraft=)
 *
 *   Players' own art (an upload runs BuilderIntake exactly as admin/builder/assets does; owner only):
 *   POST maps/drafts/{id}/art {name, file2, file3?, cc0: true, tool?, prompt?, inputs?, role?}
 *                                         201 {report, asset, op, kept: true, name, usage}: kept. name
 *                                         is the stored name gz_u<user id>_<name> (send the bare name,
 *                                         lowercase words joined by _; the prefix is added here, or
 *                                         may already be the caller's own); asset is the zone's
 *                                         assets{} row: origin "player", licence "CC0-1.0", author
 *                                         the player's character name, tool/prompt when sent, and
 *                                         intake's sha256, w, h, registration, inputs, intake; op is
 *                                         the asset.set that puts it in the map (sent through ops
 *                                         with If-Match, like any edit). 200 the same when that name
 *                                         already holds that picture in this map.
 *                                         400 maps_art_cc0: cc0 is not true (the form's tick, "I made
 *                                         this art, or it is already CC0, and I dedicate it to the
 *                                         public domain (CC0)."); 400 maps_art_bad_name; 422
 *                                         builder_asset_refused {report} (the intake's report says
 *                                         which check and why); 409 builder_asset_name_taken {name};
 *                                         409 maps_art_removed (a moderator removed that picture);
 *                                         413 maps_art_quota {usage, artPieces, artMB} past the map's
 *                                         PLAYER_LIMITS artPieces (40) or artMB (16 MiB of kept
 *                                         files, 2x and 3x); 413 builder_too_large {maxBody} for a
 *                                         body past MAX_ART_BODY (7,000,000 bytes: the live PHP takes
 *                                         8 MB a body, so a piece and its 3x file are about 5 MB
 *                                         together, as base64 in JSON; check the size before sending,
 *                                         a body past 8 MB never reaches this route); 429 maps_rate
 *                                         {retryAfter} past ART_PER_MINUTE uploads a minute
 *   GET  maps/drafts/{id}/art             {"art":[{name, label, sha256, w, h, bytes, url, placed,
 *                                         createdAt}], "usage":{pieces, bytes}, "artPieces", "artMB"}:
 *                                         the map's uploads (label: the name without the prefix;
 *                                         placed: the zone names it); usage is what counts
 *
 *   Sharing with testers (owner only, for share and unshare):
 *   POST maps/drafts/{id}/share           {"id","shared":true,"sharedAt"}
 *   POST maps/drafts/{id}/unshare         {"id","shared":false,"sharedAt":null}
 *   GET  maps/shared[?sort=top]           {"maps":[{id, title, author:{id, name}, basedOn:{tsid, name}|null,
 *                                         streets:[{key, tsid, label}], updatedAt, votes, facts, mine?}]}:
 *                                         every shared map, the caller's own too, whose owner the
 *                                         gate allows, newest shared first, or with sort=top most
 *                                         votes first (ties newest). To anyone, signed in or not;
 *                                         mine is MapVotes' Mine for the caller (left out for a key)
 *
 *   Versions (MapVersions, Austin 2026-12-22): once a map has one, players only ever get kept versions
 *   and the draft is its maker's own. Keeping and changing them is the owner's session only (a map key
 *   is 403 maps_key_scope: an agent edits the draft, the player decides when players get it):
 *   GET  maps/drafts/{id}/versions        {"id", "version", "versions":[Version], "max", "next", "changed"}: the
 *                                         owner's (a key may read it); changed: the draft differs from the newest
 *   POST maps/drafts/{id}/versions {note?, name?, rev?}  201 the same, with "made": n: the draft as it
 *                                         stands kept as the next version, called name ("3", "2.1"; left out,
 *                                         "next"). 400 maps_version_name, maps_version_note; 409
 *                                         maps_version_name_taken {next} (removed ones count); 409 maps_versions_full
 *                                         {max}, maps_version_same, builder_rev_conflict (the draft is past rev);
 *                                         422 maps_version_empty (no street yet); 413 maps_art_quota
 *   POST maps/drafts/{id}/versions/{n}/note {note}  its note changed
 *   POST maps/drafts/{id}/versions/{n}/main         the version Play opens; the newest means "always the newest"
 *   POST maps/drafts/{id}/versions/{n}/remove       removed for good; 409 maps_version_last for the only one
 *   POST maps/drafts/{id}/versions/{n}/draft {rev}  put back in the draft as a new rev: the same, with "rev"
 *                                         All answer as GET does; 404 maps_version_not_found for no such n
 *   Version: {n, name, note, at, streets, facts, main, newest}. n is its place in the order kept, name what
 *   players see (v2.1); neither is ever used again. facts (MapFacts):
 *   {streets, animals, quests, pictures, bytes}, as on each map of maps/shared.
 *   GET  maps/drafts/{id}/play[?v=<name>|?v=draft]  the main version, or the one called that (404
 *                                         maps_version_not_found: never another in its place); v=draft is the
 *                                         draft as it stands, its owner's only. For a map with versions the
 *                                         bundle's draft has version (n, or null for the draft) and versions.
 *   maps/shared, maps/me and maps/drafts carry version and versions on each map that has any.
 *
 *   Votes on shared maps: POST and DELETE maps/{id}/vote, and the administrators' GET
 *   admin/maps/votes, are MapVotes' (up only, after playing, one a login).
 *
 *   Propose for Ur (#1551, Austin 2026-12-18 pick A; ours, Glitch had no player maps): the maker
 *   of a shared map asks for it to be considered for the world. Owner only, the session only (a
 *   map key is 403 maps_key_scope), a shared map only; one change a map every UR_COOLDOWN seconds
 *   (429 maps_rate {retryAfter}). An administrator records Accept or Decline (MapVotes' admin
 *   routes); nothing here links a map into the world (that stays the builder CLI's link-world):
 *   POST maps/drafts/{id}/propose         {"id","ur":Ur}: proposed (200 the same when it is already
 *                                         proposed or accepted; after a decline it is proposed again);
 *                                         409 maps_propose_not_shared for a map not shared
 *   POST maps/drafts/{id}/withdraw        {"id","ur":Ur}: the proposal taken back while it waits
 *                                         (200 the same when there is none); 409 maps_proposal_decided
 *                                         {state} once it has been accepted or declined
 *   Unsharing or archiving a map takes back a proposal still waiting; a decision stays.
 *   Ur: {state: "proposed"|"accepted"|"declined"|null, proposedAt, decidedAt} (the drafts table's
 *   ur_* columns); maps/me and maps/drafts carry it on each Draft as `ur`.
 *
 *   The look (#1551, pick A: the map maker's Walk draws the walker in the player's own look):
 *   GET  me/look                          {"signedIn","appearance","patchHoodie"}: the signed-in
 *                                         character's look and nothing else (the save's appearance
 *                                         entry as its JSON text, or null; never bags, currants or
 *                                         any other entry), read only. Signed out (or a map key,
 *                                         which the engine reads as signed out) {"signedIn": false,
 *                                         "appearance": null}; a suspended account or a character
 *                                         with no save yet has appearance null. Not behind
 *                                         groddle_maps_enabled: the console's builder walks too
 *
 *   Draft: BuilderStore::list's row {id,title,rev,state,streets,hub,owner,basedOn,shared,updatedBy,updatedAt,createdAt}
 *   and, on maps/me and maps/drafts, ur (Ur, above)
 *
 *   Entrances: a shared map's way in from a street of Ur, which an administrator puts up, is MapGates'
 *   (GET maps/gates, admin/maps/gates); on maps/me an administrator also has entrances: true.
 *
 *   Agent access (MapKeys; Austin 2026-11-29: a tester points an AI agent at /maps/agents.md and lets
 *   it work in their own maps with a key, as /groddle-make does for administrators). A map key is
 *   one player's, made, listed and revoked with the session only (a key here is 403 maps_key_scope):
 *
 *   GET  maps/keys                        {"keys":[Key], "active": Key|null}: the caller's keys, newest
 *                                         first (the active one and the last MapKeys::KEEP revoked)
 *   POST maps/keys                        201 {"key": Key, "token": "gmk_<16 hex id>_<43 base64url>",
 *                                         "revoked": [<id>]}: a new key. The token is in this answer
 *                                         and nowhere else (the database keeps its sha256). One active
 *                                         key a player: making one revokes the one before (listed in
 *                                         revoked), so "Make a new key" is this call again
 *   POST maps/keys/{id}/revoke            {"id","state":"revoked","revokedAt"} (the same again for a
 *                                         key already revoked); 404 maps_key_not_found when it is not
 *                                         one of the caller's
 *
 *   Key: {id, createdAt, lastUsedAt|null, revokedAt|null, state: "active"|"revoked"}. Keys never
 *   expire (Austin 2026-11-29); lastUsedAt is written at most once a minute (MapKeys::TOUCH_EVERY).
 *
 *   The bearer: Authorization: Bearer gmk_<id>_<secret> (or X-Groddle-Map-Key: <the same>, for a
 *   host that drops Authorization). A request carrying one is judged by the key alone, never by a
 *   cookie, and acts as the key's player:
 *   - 401 maps_key_refused {reason: shape|unknown|revoked} for a token that is not a live key;
 *   - then the session's gate, for the key's player, at every request: maps off 404 maps_disabled;
 *     not let in (any more) or no character 403 maps_not_allowed; suspended 403 maps_suspended.
 *     So a key stops at once when its player is no longer let in (letIn: off the testers list with
 *     no scored report, or their credits taken back) or groddle_maps_enabled goes off (and works
 *     again if both come back: revoke it to end it for good);
 *   - it reaches maps/me (with "key": {id}), maps/drafts (list, create, fork), maps/drafts/{id},
 *     ops, archive, play, art (list and upload), maps/shared, maps/guide and
 *     maps/drafts/{id}/validate. share, unshare and maps/keys answer it 403 maps_key_scope (the
 *     player shares and makes keys in the maker); every other route, the admin ones and the import
 *     included, reads it as signed out (the engine reads no Bearer token);
 *   - an art upload with a key takes "dedicateCC0": true in place of the form's tick (cc0 is not
 *     read; 400 maps_art_cc0 without it): sending it says what CC0_TICK says, for the player;
 *   - rates: writes (create, ops) share PLAYER_LIMITS writesPerMinute (20) with the player's own
 *     session, counted from the revisions; uploads ART_PER_MINUTE a minute and, through keys,
 *     MapKeys::ART_PER_HOUR (20) an hour; every other keyed call MapKeys::READS_PER_MINUTE (120)
 *     a minute a key. Over any: 429 maps_rate {retryAfter} with Retry-After;
 *   - every keyed write is in the revision log with author "key:<id>" (the draft's owner stays the
 *     player), and a keyed upload's created_by is "key:<id>".
 *
 *   Helpers for agents (the session or a key; read only):
 *   GET  maps/guide                       MapsGuide::guide(): {format: "groddle-maps-guide/1", readme,
 *                                         limits (PLAYER_LIMITS), maxDrafts, hubId, rates, art (the
 *                                         upload's rules), templates [{id, name, words, profile,
 *                                         height, roles}] (the editor's js/builder/templates.js),
 *                                         ops [{op, allowed, why?}], refused (OP_REFUSED), street
 *                                         {size bands, max}, layerRoles (the shipped streets' bands,
 *                                         style-profiles.json's default, as the CLI's guide prints
 *                                         them), decoCatalog (its URL), decoArt (a deco's picture URL)}
 *   POST maps/drafts/{id}/validate        501 maps_validate_local {how, context}: the community
 *                                         profile's validator is the game's (public/js/builder/
 *                                         validate.js with reach-graph.js's jump physics), too big to
 *                                         keep twice in PHP, and the site's builder worker is not on
 *                                         the live host. Run it locally from the public game repo
 *                                         (/maps/agents.md says how); context is what it needs that
 *                                         the draft does not hold: {rev, profile: "community", owner,
 *                                         artUsage {pieces, bytes}, basedOn, ownLabels [the street
 *                                         names on the caller's other maps, lower case]}. 404 as play
 *
 *   The readme's pages (MapsAgentsPage), to anyone while groddle_maps_enabled is on (else the
 *   site's 404), drawn from the game build's public/assets/content/maps-agents.md (a byte copy of
 *   the game's docs/maps/agents.md; a 404 until a build carries it):
 *   GET  /maps/agents.md                  text/markdown; charset=utf-8, the file as it is
 *   GET  /maps/agents/                    the same text as a page in the site's look, drawn here from
 *                                         the markdown, so the page and the .md never drift
 *
 * The art itself is a page route, so an image request with the session cookie can load it:
 *
 *   GET  /maps-art/{id}/{sha256}[?size=3] the kept WebP (2x, or the 3x), only for art of origin
 *                                         player that the map {id} names (or, for its owner, art
 *                                         uploaded into it not yet placed), only to someone the play
 *                                         route would answer, while groddle_maps_enabled is on; with
 *                                         /builder-art/'s closed headers (BuilderArt::headers: image/webp,
 *                                         nosniff, CSP default-src 'none'; sandbox, private, no-store).
 *                                         Anything else is the site's 404 (MapsArt)
 *
 * And the administrators' (AdminMapImport, AdminBuilderAssets: an administrator's session or a
 * builder key, BuilderAuth, so groddle_builder_enabled must be on):
 *
 *   POST admin/maps/import/art {owner, name, file2, file3?, tool?, prompt?, inputs?, role?}
 *                                         one piece of a map's art ahead of the import, one per request
 *                                         (each body under MAX_ART_BODY, 7,000,000 bytes, or 413
 *                                         builder_too_large {maxBody}): BuilderIntake as a player's
 *                                         upload (maker the owner's character name, CC0-1.0, origin
 *                                         player), kept for that owner in no map yet. name is already
 *                                         the owner's (gz_u<owner>_...). 201 {name, sha256, kept: true,
 *                                         pending: true, report}; sending the same name and picture
 *                                         again is 200 {kept: false} (safe to retry); the same name
 *                                         with another picture replaces a piece not yet in a map.
 *                                         400 maps_import_bad {field}; 404 maps_import_owner; 422
 *                                         builder_asset_refused {report}; 409 builder_asset_name_taken
 *                                         (the name is in a map already); 409 maps_art_removed; 413
 *                                         maps_art_quota past artPieces pieces waiting for one owner.
 *                                         Pieces no import takes within PENDING_TTL (a day) are
 *                                         deleted by the next call to either import route
 *                                         With {into: <map id>} (below) a piece that map already holds
 *                                         under this name with this picture is 200 {kept: false, reused: true}.
 *   POST admin/maps/import {owner, title, zone, art?:[{name, file2, ...}], share?, into?, note?, firstNote?}
 *                                         puts a whole map in a player's name: owner is the
 *                                         user id (a player with a character); title as a map's
 *                                         (titleRefused); zone a groddle-zone/1 document of which
 *                                         only streets and assets are read (its id, rev, title and hub
 *                                         are the server's: m<owner>-<6 hex>, rev 1, hub 899 named
 *                                         after the title; edits must be empty and basedOn is none);
 *                                         every gz_ asset row and sprite in the zone names a piece sent
 *                                         ahead through import/art for this owner, or one in art[]
 *                                         (fine for a small map: the body is under MAX_ART_BODY too).
 *                                         Each street goes through allow() and BuilderOps (the
 *                                         community allowlist), the zone through check() with
 *                                         PLAYER_LIMITS, inline art through BuilderIntake, all of it
 *                                         through artPieces/artMB, and the owner's maxDrafts; all or
 *                                         nothing (the pieces are attached to the map in the same
 *                                         transaction). share: true shares it with testers at once.
 *                                         into: a map of the owner's, not archived: the pack becomes that
 *                                         map's next version (note; as, its name) instead of a new map. With no versions yet
 *                                         its draft is first kept as v1 (firstNote); then the draft is replaced
 *                                         by the pack (a new rev, the old one stays in the revisions) and kept.
 *                                         Its address, votes, plays, sharing and entrance stay. Pieces the map
 *                                         holds already may be named again. All or nothing; share is not read.
 *                                         404 maps_not_found; 400 maps_version_note, maps_version_name; 409
 *                                         maps_versions_full, maps_version_same, maps_version_name_taken; 413 maps_art_quota (a version's, or the map's 96 MB)
 *                                         201 {id, rev, title, owner:{id, name}, shared, art:[{name, sha256, kept}]}
 *                                         and with into: version, versions, made: [n, ...]
 *                                         400 maps_import_bad {field}; 400 maps_bad_title; 404
 *                                         maps_import_owner; 404 maps_disabled; 403 maps_op_not_allowed
 *                                         {op: where (edits, assets/<name>, streets/<n>, sprite <name>),
 *                                         reason} (a gz_ name with no piece is new_art); 422
 *                                         builder_invalid {op, reason} or {findings} (the limits); 422
 *                                         builder_asset_refused {art: index, report}; 409
 *                                         builder_asset_name_taken {name}; 409 maps_art_removed; 413
 *                                         maps_art_quota; 413 builder_too_large {maxBody}; 429
 *                                         maps_quota. Both import routes: a key needs drafts:write and
 *                                         assets:write (403 builder_key_scope)
 *   GET  admin/builder/assets?origin=player   every player upload with its owner {id, name}, draft and
 *                                         removed (AdminBuilderAssets)
 *   DELETE admin/builder/assets/{name}    a player upload removed: its files are emptied and it is
 *                                         marked removed (the name and the picture stay taken, so it
 *                                         cannot come back under either), the map keeps its asset row
 *                                         and draws the missing-art fallback. {name, draft, owner, removed: true}
 *
 * The gate, first in every route: the site option groddle_maps_enabled off answers 404
 * maps_disabled to everyone (a release ships it dark, like groddle_builder_enabled); signed out 401;
 * then only the players let in (letIn: an administrator, a player named in groddle_maps_testers
 * (user ids), or, since Austin 2026-11-29 "open it for anyone who's received any scoring", a player
 * whose login has a report credit worth more than 0 points on any of its characters, ReportCredits)
 * and with a character, not suspended: anyone else 403 maps_not_allowed with NOT_ALLOWED (maps/me
 * answers them with allowed false). A
 * draft that is not the caller's, or is archived, is 404 maps_not_found (a shared one is the
 * caller's to play only). The owner is always the session's user, never anything the request says.
 * Two routes only look, and answer anyone while groddle_maps_enabled is on (looker()): the play
 * bundle (for a shared map, or the caller's own) and maps/shared. Making, editing, art and sharing
 * stay with the testers.
 *
 * A player's map is held to BuilderOps::PLAYER_LIMITS (8 streets, 6,000 by 3,000, 512 KB, 200 ops
 * a batch, 20 writes a minute: 429 maps_rate with Retry-After, 160 pieces and 32 MiB of own art) and
 * to the op allowlist (allow()): art is Tiny Speck's library (origin tinyspeck-cc0) or art its owner
 * uploaded into this map (origin player, gz_u<owner>_ names), nothing else; no ways in on shipped
 * streets (edit.*), no hub (hub.set; its region map, hubmap.set, draws its own streets only; every map is in hub HUB_ID, named after
 * the map, which this keeps when the title changes), and signposts lead only to the map's own
 * streets. Titles: 1 to 48 characters, nothing the word filter catches, no "glitch", no em dash.
 */
final readonly class PlayerMaps
{
    public const ENABLED = 'groddle_maps_enabled';
    public const TESTERS = 'groddle_maps_testers';
    /** The players' maps' hub (the schema's ids are 1-4 digits; Tiny Speck's run 1-143, the builder's new hubs 900-999). */
    public const HUB_ID = '899';
    public const MAX_DRAFTS = 5;
    public const TITLE_MAX = 48;
    /** Uploads a player may send in a minute (their own art). */
    public const ART_PER_MINUTE = 10;
    /** The most maps maps/shared lists. */
    public const MAX_SHARED = 200;
    /** The page route the map's own art is served from (MapsArt): /maps-art/<draft id>/<sha256>. */
    public const ART_PATH = '/maps-art/';
    /**
     * The most bytes one request with art may be (an upload here, AdminMapImport's two routes): the
     * live site's PHP takes at most 8 MB a body (post_max_size 8M), so a request stays under 7 MB,
     * which as base64 is a piece and its 3x file of about 5 MB together.
     */
    public const MAX_ART_BODY = 7_000_000;
    /** The upload form's tick, word for word (the game shows it; cc0: true says it was ticked). */
    public const CC0_TICK = 'I made this art, or it is already CC0, and I dedicate it to the public domain (CC0).';
    public const OP_REFUSED = [
        'hub' => 'A map keeps its own hub, named after it.',
        'region' => 'A map\'s region map draws only the map\'s own streets, with no ways out.',
        'edit' => 'A map cannot add ways in on the world\'s streets.',
        'new_art' => 'Maps use Tiny Speck\'s art library and art you uploaded into this map.',
        'connect_out' => 'A signpost in a map leads only to the map\'s own streets.',
        'title' => 'Give the map a title of up to 48 characters, with no rude words.',
    ];
    /** What a player not let in is told (the refusals' message and /maps/make/'s note), in Austin's words. */
    public const NOT_ALLOWED = 'I\'ve opened the map maker to everyone whose reports have helped the game. Send me a report from the game, and once it leads to a change, you\'re in.';
    /** Propose for Ur: the seconds a map waits between a propose and a withdraw (each is one change). */
    public const UR_COOLDOWN = 30;
    /** The decisions an administrator records (MapVotes::decide), as stored in ur_decision. */
    public const UR_DECISIONS = ['accept' => 'accepted', 'decline' => 'declined'];
    /** Propose for Ur's refusals, in player words (no em dashes). */
    public const UR_WORDS = [
        'key' => 'A map key cannot propose a map for Ur. Do that in the map maker.',
        'not_shared' => 'Share this map first, then you can propose it for Ur.',
        'accepted' => 'This map has been accepted for Ur already.',
        'declined' => 'This map was declined for Ur. You can propose it again.',
        'rate' => 'That is a lot of changes at once. Try again in a moment.',
    ];
    /** The most bytes of a save's appearance entry me/look answers (a look is a few hundred). */
    public const LOOK_MAX = 16384;
    private const BASE = '/groddle/v1/maps';

    public function __construct(private Seams $minn)
    {
    }

    /** Whether the map maker is on for this site (groddle_maps_enabled). */
    public static function enabled(Seams $minn): bool
    {
        return in_array(strtolower(trim((string) ($minn->site->option(self::ENABLED) ?? ''))), ['1', 'yes', 'true', 'on'], true);
    }

    /** The testers' user ids (groddle_maps_testers: ids split by anything not a digit, or a JSON list). @return list<int> */
    public static function testers(Seams $minn): array
    {
        $raw = $minn->site->option(self::TESTERS);
        $parts = is_array($raw) ? $raw : preg_split('/[^0-9]+/', (string) ($raw ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach (is_array($parts) ? $parts : [] as $p) {
            $id = (int) $p;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Who may make maps here: 'disabled', 'signed_out', 'not_allowed' (not let in: letIn),
     * 'not_player' (no character), 'suspended', or 'allowed'; and the user's id.
     *
     * @return array{0: string, 1: int}
     */
    public static function access(Seams $minn): array
    {
        if (!self::enabled($minn)) {
            return ['disabled', 0];
        }
        $user = $minn->user();
        if ($user === null) {
            return ['signed_out', 0];
        }
        return [self::allowedUser($minn, $user->id), $user->id];
    }

    /**
     * The gate for one user, signed in or not (a shared map's owner and a map key's player are judged
     * by it too, at every request): 'not_allowed' (not let in: letIn), 'not_player' (no character),
     * 'suspended' or 'allowed'.
     */
    public static function allowedUser(Seams $minn, int $id): string
    {
        $db = $minn->db;
        if (!self::letIn($minn, $id)) {
            return 'not_allowed';
        }
        if ($db->value('SELECT 1 FROM ' . $db->table(Characters::TABLE) . ' WHERE user_id = ?', [$id]) === null && !Capabilities::fromDb($db)->can($id, 'manage_options')) {
            return 'not_player';
        }
        if (AdminConsole::banned($db, $id) !== null) {
            return 'suspended';
        }
        return 'allowed';
    }

    /**
     * Whether this account is let into the map maker, before the character and suspension checks:
     * named in groddle_maps_testers, an administrator, or scored. Cheapest first: the option, the
     * account's roles, then one indexed query (scored).
     */
    public static function letIn(Seams $minn, int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        return in_array($id, self::testers($minn), true)
            || Capabilities::fromDb($minn->db)->can($id, Team::CAP)
            || self::scored($minn->db, $id);
    }

    /**
     * Whether any character of this account's login (Logins: the login's own row and its extra
     * characters, retired ones included) has a report credit worth more than 0 points, the credits
     * the Contribute page's board adds up (ReportCredits; ReportCredits::EXCLUDED's never count, as
     * they are never on the board). One query on the credits' (player_user_id, points) key, the
     * login's characters found by the logins table's own keys inside it; read fresh every request,
     * so a credit lets its player in at once and a credit taken back shuts the maker (and their
     * keys) again.
     */
    public static function scored(Db $db, int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $logins = $db->table(Logins::TABLE);
        return $db->value('SELECT 1 FROM ' . $db->table(ReportCredits::TABLE) . ' c WHERE c.points > 0 AND c.player_user_id NOT IN (?) AND c.player_user_id IN ('
            . 'SELECT ?'
            . " UNION SELECT login_id FROM {$logins} WHERE user_id = ?"
            . " UNION SELECT user_id FROM {$logins} WHERE login_id = ?"
            . " UNION SELECT s.user_id FROM {$logins} s JOIN {$logins} me ON me.login_id = s.login_id WHERE me.user_id = ?"
            . ') LIMIT 1', [ReportCredits::EXCLUDED, $id, $id, $id, $id]) !== null;
    }

    /**
     * A player's art name as kept: gz_u<owner>_ and their own name (lowercase words joined by _),
     * from the bare name or one already carrying their own prefix; null when it is not one.
     */
    public static function artName(int $owner, mixed $name): ?string
    {
        if (!is_string($name) || $owner <= 0) {
            return null;
        }
        $prefix = 'gz_u' . $owner . '_';
        $bare = str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
        if (preg_match('/^[a-z0-9]+(?:_[a-z0-9]+)*$/', $bare) !== 1 || strlen($prefix . $bare) > BuilderIntake::NAME_MAX) {
            return null;
        }
        return $prefix . $bare;
    }

    /**
     * One piece of a player's art through BuilderIntake, exactly as the admin builder's intake: the
     * name made theirs (artName), the maker their character name, the licence a CC0 1.0 dedication;
     * the kept row is then origin player, licence CC0-1.0. $item: name, file2, file3?, tool?,
     * prompt?, inputs?, role?. Null when the name is not one (maps_art_bad_name is the caller's).
     *
     * @param array<string, mixed> $item
     * @return array{ok: bool, report: array<string, mixed>, file2: ?string, file3: ?string, asset: ?array<string, mixed>}|null
     */
    public static function intakeArt(array $item, int $owner, string $author, string $root): ?array
    {
        $name = self::artName($owner, $item['name'] ?? null);
        if ($name === null) {
            return null;
        }
        $in = ['name' => $name, 'licence' => 'own-work-CC0', 'author' => $author, 'file2' => $item['file2'] ?? null];
        foreach (['file3', 'tool', 'prompt', 'inputs', 'role'] as $k) {
            if (array_key_exists($k, $item)) {
                $in[$k] = $item[$k];
            }
        }
        $done = BuilderIntake::intake($in, ['library' => AdminBuilderAssets::library($root), 'palette' => AdminBuilderAssets::palette($root)]);
        if ($done['ok'] && is_array($done['asset'])) {
            $done['asset'] = ['origin' => BuilderAssets::PLAYER, 'licence' => 'CC0-1.0'] + $done['asset'];
            $done['report']['licence'] = 'CC0-1.0';
        }
        return $done;
    }

    /** The intake report's first refusal, in its words. @param array<string, mixed> $report */
    public static function firstRefusal(array $report): string
    {
        foreach ($report['findings'] ?? [] as $f) {
            if (($f['severity'] ?? '') === 'refuse') {
                return (string) $f['message'];
            }
        }
        return 'That art was not taken.';
    }

    /** The URL a map's own art is served at (MapsArt). */
    public static function artUrl(string $draft, string $sha): string
    {
        return self::ART_PATH . $draft . '/' . $sha;
    }

    /** The character name the game shows for a user (Characters::namesOf), or ''. */
    public static function nameOf(Seams $minn, int $id): string
    {
        return (new Characters($minn->db))->namesOf([$id])[$id] ?? '';
    }

    /** A title's refusal reason, or null when it may be a map's title. */
    public static function titleRefused(mixed $title): ?string
    {
        if (!is_string($title)) {
            return 'title';
        }
        $t = trim($title);
        if ($t === '' || mb_strlen($t) > self::TITLE_MAX || stripos($t, 'glitch') !== false || str_contains($t, "\u{2014}") || WordFilter::has($t)) {
            return 'title';
        }
        return null;
    }

    #[Route(Method::Get, self::BASE . '/me', policy: new Policy(Access::Public))]
    public function me(Request $request): Response
    {
        [$status, $user, $key] = $this->status($request);
        $this->refuseOff($status);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        $allowed = $status === 'allowed';
        return self::fresh(Response::json([
            'enabled' => true,
            'allowed' => $allowed,
            'reason' => $allowed ? null : $status,
            'drafts' => $allowed ? self::withUr($this->minn->db, $this->store()->owned($user)) : [],
            'maxDrafts' => self::MAX_DRAFTS,
            'limits' => BuilderOps::PLAYER_LIMITS,
            'hubId' => self::HUB_ID,
        ] + ($key === null ? [] : ['key' => ['id' => $key]])
            // An administrator may put a shared map's entrance on a street of Ur (MapGates), from the map maker.
            + ($key === null && $allowed && Capabilities::fromDb($this->minn->db)->can($user, 'manage_options') ? ['entrances' => true] : [])));
    }

    #[Route(Method::Get, self::BASE . '/drafts', policy: new Policy(Access::Public))]
    public function drafts(Request $request): Response
    {
        $user = $this->gate($request);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        return self::fresh(Response::json(['drafts' => self::withUr($this->minn->db, $this->store()->owned($user)), 'maxDrafts' => self::MAX_DRAFTS]));
    }

    #[Route(Method::Post, self::BASE . '/drafts', policy: new Policy(Access::Public))]
    public function create(Request $request): Response
    {
        $user = $this->gate($request);
        $body = BuilderOps::decode($request->body);
        $title = is_object($body) ? ($body->title ?? null) : null;
        if (self::titleRefused($title) !== null) {
            throw new RestError('maps_bad_title', self::OP_REFUSED['title'], 400);
        }
        $title = trim((string) $title);
        $fork = is_object($body) ? ($body->fork ?? null) : null;
        if ($fork !== null && (!is_string($fork) || $fork === '')) {
            throw new RestError('maps_bad_fork', 'Name the street to start from by its tsid.', 400);
        }
        $store = $this->store();
        if ($store->live($user) >= self::MAX_DRAFTS) {
            throw new RestError('maps_quota', 'You have ' . self::MAX_DRAFTS . ' maps already. Archive one to start another.', 429, ['maxDrafts' => self::MAX_DRAFTS]);
        }
        if (($wait = $this->rateWait($user)) !== null) {
            return $wait;
        }
        $hub = (object) ['id' => self::HUB_ID, 'name' => $title];
        for ($try = 0; ; $try++) {
            $id = 'm' . $user . '-' . bin2hex(random_bytes(3));
            $streets = [];
            $assets = null;
            $basedOn = null;
            if (is_string($fork)) {
                $made = MapFork::fork(StaticRoot::fromSite($this->minn)->dir, $fork, $id, $title, self::HUB_ID);
                if ($made === null) {
                    throw new RestError('maps_bad_fork', 'There is no street like that to start from.', 404);
                }
                $streets = [$made['draftStreet']];
                $assets = $made['assets'];
                $basedOn = $made['basedOn'];
            }
            try {
                $zone = $store->create($id, $title, $hub, $this->author($request, $user), $user, null, $user, $streets, $assets, $basedOn);
            } catch (RestError $e) {
                if ($e->errorCode === 'builder_exists' && $try < 3) {
                    continue;
                }
                if ($e->errorCode === 'builder_invalid' && $basedOn !== null) {
                    throw new RestError('maps_fork_too_big', 'That street is too big to start a map from: ' . $e->getMessage(), 422, $e->extra);
                }
                throw $e;
            }
            return Response::json($zone, 201)->withHeader('ETag', '"1"')->withHeader('Cache-Control', 'no-store');
        }
    }

    #[Route(Method::Get, self::BASE . '/drafts/{id:[a-z0-9-]+}', policy: new Policy(Access::Public))]
    public function draft(Request $request, string $id): Response
    {
        $row = $this->own($this->gate($request), $id);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        $etag = '"' . $row['rev'] . '"';
        if (trim((string) $request->header('if-none-match')) === $etag) {
            return (new Response(304, ['ETag' => $etag, 'Cache-Control' => 'no-store']))->withoutBody();
        }
        return Response::json($row['zone'])->withHeader('ETag', $etag)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/ops', policy: new Policy(Access::Public))]
    public function ops(Request $request, string $id): Response
    {
        $user = $this->gate($request);
        $this->own($user, $id);
        $ifMatch = AdminBuilder::ifMatch($request);
        $limits = BuilderOps::PLAYER_LIMITS;
        if (strlen($request->body) > $limits['zoneBytes'] + 65536) {
            throw new RestError('builder_too_large', 'A map is at most ' . intdiv($limits['zoneBytes'], 1024) . ' KB.', 413);
        }
        $body = BuilderOps::decode($request->body);
        $ops = is_object($body) ? ($body->ops ?? null) : null;
        if (!is_array($ops) || !array_is_list($ops) || $ops === []) {
            throw new RestError('builder_bad_op', 'Send {"ops": [...]} with at least one op.', 400);
        }
        if (count($ops) > $limits['opsPerBatch']) {
            throw new RestError('builder_too_large', 'At most ' . $limits['opsPerBatch'] . ' ops in a batch.', 413);
        }
        if (($wait = $this->rateWait($user)) !== null) {
            return $wait;
        }
        $note = is_object($body) && is_string($body->note ?? null) ? mb_substr(trim($body->note), 0, 200) : '';
        $own = (new BuilderAssets($this->minn->db))->ownedNames($id, $user);
        $done = $this->store()->write($id, $ifMatch, static function (\stdClass $zone) use ($ops, $own): array {
            $changed = [];
            foreach ($ops as $i => $op) {
                $why = self::allow($zone, $op, $own);
                if ($why !== null) {
                    throw new RestError('maps_op_not_allowed', self::OP_REFUSED[$why], 403, ['op' => $i, 'reason' => $why]);
                }
                try {
                    $r = BuilderOps::apply($zone, $op);
                } catch (BuilderOpError $e) {
                    throw new RestError('builder_invalid', $e->getMessage(), 422, ['op' => $i, 'reason' => $e->errorCode]);
                }
                foreach ($r['changed'] as $c) {
                    if (!in_array($c, $changed, true)) {
                        $changed[] = $c;
                    }
                }
            }
            // The hub is the map's, named after it (allow() never lets hub.set through).
            if (($zone->hub ?? null) instanceof \stdClass && is_string($zone->title ?? null)) {
                $zone->hub->name = $zone->title;
            }
            return [$zone, BuilderOps::summary($ops), count($ops), ['changed' => $changed]];
        }, $this->author($request, $user), $user, $note);
        return Response::json(['rev' => $done['rev'], 'changed' => $done['extra']['changed'] ?? []])->withHeader('ETag', '"' . $done['rev'] . '"');
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/archive', policy: new Policy(Access::Public))]
    public function archive(Request $request, string $id): Response
    {
        $user = $this->gate($request);
        $this->own($user, $id);
        $this->store()->archive($id, $user);
        self::dropWaitingProposal($this->minn->db, $id);
        return Response::json(['id' => $id, 'state' => 'archived'])->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, self::BASE . '/drafts/{id:[a-z0-9-]+}/play', policy: new Policy(Access::Public))]
    public function play(Request $request, string $id): Response
    {
        [$user, $standing] = $this->looker($request);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        $row = $this->playable($user, $id);
        $db = $this->minn->db;
        [$zone, $version, $versions] = $this->version($request, $row, $user);
        $row['zone'] = $zone;
        $listed = MapVotes::listed($this->minn, $row);
        // The play that unlocks voting: a player's own session loading a listed map (never a guest's, never a key's).
        if ($listed && $standing === 'player') {
            MapVotes::recordPlay($db, $id, $user, null, $version);
        }
        $art = self::artFor($row['zone'], $id, (new BuilderAssets($db))->ownedNames($id, $row['owner']));
        $extra = ['shared' => $row['shared'], 'mine' => $user > 0 && $row['owner'] === $user, 'author' => ['id' => $row['owner'], 'name' => self::nameOf($this->minn, $row['owner'])]];
        $extra['vote'] = $listed && $standing !== 'key'
            ? ['votes' => MapVotes::counts($db, [$id])[$id]] + MapVotes::mine($db, [$id => $row['owner']], $standing, $user, [$id => $version === null ? null : ['n' => $version, 'first' => min(array_column($versions, 'n'))]])[$id]
            : null;
        $versions = MapVotes::withVotes($db, [$id => $versions])[$id] ?? [];
        if ($versions !== []) {
            $extra += ['version' => $version, 'versions' => $versions];
        }
        return self::fresh(Response::json(self::bundle($row['zone'], $row['basedOn'], $art, $extra)));
    }

    /**
     * Which zone a play asks for (?v=): the main version, the one of that name, or the owner's draft
     * (v=draft; or no versions, as ever). An unknown one is a 404, never another in its place.
     *
     * @param array<string, mixed> $row a playable map
     * @return array{0: \stdClass, 1: ?int, 2: list<array<string, mixed>>}
     */
    private function version(Request $request, array $row, int $user): array
    {
        $store = new MapVersions($this->minn->db);
        $list = $store->of($row['id']);
        $v = $request->query('v');
        $v = is_string($v) ? $v : '';
        if ($v === 'draft' || ($v === '' && $list === [])) {
            if ($v === 'draft' && ($user <= 0 || $row['owner'] !== $user)) {
                throw new RestError('maps_version_not_found', MapVersions::WORDS['none'], 404);
            }
            return [$row['zone'], null, $list];
        }
        $n = $v === '' ? MapVersions::main($list) : MapVersions::named($list, $v);
        $zone = $n === null ? null : $store->zone($row['id'], $n);
        return [$zone ?? throw new RestError('maps_version_not_found', MapVersions::WORDS['none'], 404), $n, $list];
    }

    #[Route(Method::Get, self::BASE . '/drafts/{id:[a-z0-9-]+}/versions', policy: new Policy(Access::Public))]
    public function versions(Request $request, string $id): Response
    {
        $row = $this->own($this->gate($request), $id);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        return $this->versionsOf($row['id']);
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/versions', policy: new Policy(Access::Public))]
    public function keepVersion(Request $request, string $id): Response
    {
        [$user, $body] = $this->versionWrite($request, $id);
        $note = self::versionNoteOf($body);
        $name = MapVersions::name($body->name ?? null) ?? throw new RestError('maps_version_name', MapVersions::WORDS['name'], 400);
        if (($wait = $this->rateWait($user)) !== null) {
            return $wait;
        }
        $rev = $body->rev ?? null;
        $n = (new MapVersions($this->minn->db))->keep($id, $note, (string) $user, is_int($rev) ? $rev : null, null, $name);
        return $this->versionsOf($id, ['made' => $n], 201);
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/versions/{n:[1-9][0-9]{0,6}}/note', policy: new Policy(Access::Public))]
    public function versionNote(Request $request, string $id, string $n): Response
    {
        [, $body] = $this->versionWrite($request, $id);
        (new MapVersions($this->minn->db))->rename($id, (int) $n, self::versionNoteOf($body));
        return $this->versionsOf($id);
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/versions/{n:[1-9][0-9]{0,6}}/main', policy: new Policy(Access::Public))]
    public function versionMain(Request $request, string $id, string $n): Response
    {
        $this->versionWrite($request, $id);
        (new MapVersions($this->minn->db))->setMain($id, (int) $n);
        return $this->versionsOf($id);
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/versions/{n:[1-9][0-9]{0,6}}/remove', policy: new Policy(Access::Public))]
    public function versionRemove(Request $request, string $id, string $n): Response
    {
        $this->versionWrite($request, $id);
        (new MapVersions($this->minn->db))->remove($id, (int) $n);
        return $this->versionsOf($id);
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/versions/{n:[1-9][0-9]{0,6}}/draft', policy: new Policy(Access::Public))]
    public function versionDraft(Request $request, string $id, string $n): Response
    {
        [$user, $body] = $this->versionWrite($request, $id);
        if (!is_int($body->rev ?? null)) {
            throw new RestError('builder_rev_required', 'Say which rev of the draft this goes over: {"rev": n}.', 428);
        }
        if (($wait = $this->rateWait($user)) !== null) {
            return $wait;
        }
        return $this->versionsOf($id, ['rev' => (new MapVersions($this->minn->db))->restore($id, (int) $n, $body->rev, (string) $user, $user)]);
    }

    /** The map's versions as every versions route answers them. @param array<string, mixed> $more */
    private function versionsOf(string $id, array $more = [], int $status = 200): Response
    {
        $store = new MapVersions($this->minn->db);
        $list = $store->of($id);
        $draft = $this->store()->find($id);
        $newest = $list === [] ? null : $store->zone($id, $list[0]['n']);
        return self::fresh(Response::json(['id' => $id, 'version' => MapVersions::main($list), 'versions' => $list, 'max' => MapVersions::MAX, 'next' => $store->next($id), 'changed' => $draft !== null && ($newest === null || MapVersions::hash($newest) !== MapVersions::hash($draft['zone']))] + $more, $status));
    }

    /** A change to a map's versions: the session's own map only, never a key's. @return array{0: int, 1: \stdClass} the user and the body */
    private function versionWrite(Request $request, string $id): array
    {
        if (MapKeys::tokenOf($request) !== null) {
            throw new RestError('maps_key_scope', MapVersions::WORDS['key'], 403);
        }
        $user = $this->gate($request, false);
        $this->own($user, $id);
        $body = BuilderOps::decode($request->body);
        return [$user, $body instanceof \stdClass ? $body : new \stdClass()];
    }

    private static function versionNoteOf(\stdClass $body): string
    {
        return MapVersions::note($body->note ?? null) ?? throw new RestError('maps_version_note', MapVersions::WORDS['note'], 400);
    }

    /**
     * The play bundle: AdminBuilder::bundle's shape with no edits (a map never has any), the map's
     * own art ($art: name => {sha256, url}, artFor), and the street it was based on; $extra adds to
     * draft (shared, mine, author).
     *
     * @param array{tsid: string, name: string, street: string}|null $basedOn
     * @param array<string, array{sha256: string, url: string}> $art
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public static function bundle(\stdClass $zone, ?array $basedOn, array $art = [], array $extra = []): array
    {
        $b = AdminBuilder::bundle($zone);
        $b['draft']['basedOn'] = $basedOn === null ? null : ['tsid' => $basedOn['tsid'], 'name' => $basedOn['name']];
        $b['draft'] += $extra;
        // What it would take to bring it to Ur, in its maker's words: public, on the map's own page.
        if (is_string($zone->proposal ?? null) && BuilderOps::proposal($zone->proposal) && trim($zone->proposal) !== '') {
            $b['proposal'] = $zone->proposal;
        }
        $b['edits'] = [];
        $b['art'] = (object) $art;
        return $b;
    }

    /**
     * PURE: the map's own art for the play bundle: every gz_ row of origin player the zone names
     * whose upload is still kept for this map ($live, BuilderAssets::ownedNames; a removed one is
     * left out, so the game draws its fallback).
     *
     * @param array<string, bool> $live
     * @return array<string, array{sha256: string, url: string}>
     */
    public static function artFor(\stdClass $zone, string $draft, array $live): array
    {
        $out = [];
        $assets = $zone->assets ?? null;
        foreach ($assets instanceof \stdClass ? get_object_vars($assets) : [] as $name => $row) {
            $name = (string) $name;
            if (isset($live[$name]) && $row instanceof \stdClass && ($row->origin ?? null) === BuilderAssets::PLAYER && is_string($row->sha256 ?? null) && preg_match('/^[0-9a-f]{64}$/', $row->sha256) === 1) {
                $out[$name] = ['sha256' => $row->sha256, 'url' => self::artUrl($draft, $row->sha256)];
            }
        }
        return $out;
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/art', policy: new Policy(Access::Public))]
    public function upload(Request $request, string $id): Response
    {
        $user = $this->gate($request);
        $zone = $this->own($user, $id)['zone'];
        if (strlen($request->body) > self::MAX_ART_BODY) {
            throw self::bodyRefusal();
        }
        $body = json_decode($request->body, true, 16);
        if (!is_array($body) || array_is_list($body)) {
            throw new RestError('builder_bad_asset', 'Send the art as a JSON object: {name, file2, cc0, ...}.', 400);
        }
        $key = $this->keyId($request);
        if ($key !== null ? ($body['dedicateCC0'] ?? null) !== true : ($body['cc0'] ?? null) !== true) {
            throw $key !== null
                ? new RestError('maps_art_cc0', 'Send "dedicateCC0": true to say this: ' . self::CC0_TICK, 400)
                : new RestError('maps_art_cc0', 'Tick the box to share your art as CC0: ' . self::CC0_TICK, 400);
        }
        $name = self::artName($user, $body['name'] ?? null);
        if ($name === null) {
            throw new RestError('maps_art_bad_name', 'Name your art in lowercase words joined by _ (mossy_stump).', 400);
        }
        if (($wait = $this->artRateWait($user)) !== null || ($key !== null && ($wait = MapKeys::artWait($this->minn->db, $user)) !== null)) {
            return $wait;
        }
        $assets = new BuilderAssets($this->minn->db);
        $existing = $assets->find($name);
        $again = $existing !== null && $existing['draft'] === $id && $existing['origin'] === BuilderAssets::PLAYER;
        $limits = BuilderOps::PLAYER_LIMITS;
        $versions = new MapVersions($this->minn->db);
        $usage = $versions->usage($id, $zone);
        if (!$again && $usage['pieces'] >= $limits['artPieces']) {
            throw self::quotaRefusal($usage);
        }
        $done = self::intakeArt(['name' => $name] + $body, $user, self::nameOf($this->minn, $user), StaticRoot::fromSite($this->minn)->dir) ?? throw new RestError('maps_art_bad_name', 'Name your art in lowercase words joined by _ (mossy_stump).', 400);
        if (!$done['ok']) {
            throw new RestError('builder_asset_refused', self::firstRefusal($done['report']), 422, ['report' => $done['report']]);
        }
        $size = strlen((string) $done['file2']) + strlen((string) ($done['file3'] ?? ''));
        if (!$again && $usage['bytes'] + $size > $limits['artMB'] * 1048576) {
            throw self::quotaRefusal($usage);
        }
        if (!$again && $usage['total'] + $size > MapVersions::TOTAL_ART_MB * 1048576) {
            throw MapVersions::totalRefusal($usage['total']);
        }
        [$asset, $new] = $assets->keepPlayer($id, $user, $done, $this->author($request, $user));
        return Response::json(['report' => $done['report'], 'asset' => $asset, 'op' => ['op' => 'asset.set', 'name' => $name, 'asset' => $asset], 'kept' => $new, 'name' => $name, 'usage' => $versions->usage($id, $zone)], $new ? 201 : 200)->withHeader('Cache-Control', 'no-store');
    }

    #[Route(Method::Get, self::BASE . '/drafts/{id:[a-z0-9-]+}/art', policy: new Policy(Access::Public))]
    public function art(Request $request, string $id): Response
    {
        $user = $this->gate($request);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        $row = $this->own($user, $id);
        $assets = new BuilderAssets($this->minn->db);
        $versions = new MapVersions($this->minn->db);
        $named = $row['zone']->assets ?? null;
        $prefix = 'gz_u' . $user . '_';
        $out = [];
        foreach ($assets->forDraft($id) as $a) {
            if (!in_array($a['origin'], [BuilderAssets::PLAYER, BuilderAssets::REMOVED], true) || $a['owner'] !== $user) {
                continue;
            }
            $sha = (string) ($a['asset']['sha256'] ?? '');
            $removed = $a['origin'] === BuilderAssets::REMOVED;
            $out[] = [
                'name' => $a['name'],
                'label' => str_starts_with($a['name'], $prefix) ? substr($a['name'], strlen($prefix)) : $a['name'],
                'sha256' => $sha,
                'w' => $a['w'],
                'h' => $a['h'],
                'bytes' => $a['bytes'],
                'url' => $removed ? null : self::artUrl($id, $sha),
                'placed' => $named instanceof \stdClass && property_exists($named, $a['name']),
                'removed' => $removed,
                'createdAt' => $a['createdAt'],
            ];
        }
        $limits = BuilderOps::PLAYER_LIMITS;
        return self::fresh(Response::json(['art' => $out, 'usage' => $versions->usage($id, $row['zone']), 'artPieces' => $limits['artPieces'], 'artMB' => $limits['artMB'], 'totalMB' => MapVersions::TOTAL_ART_MB]));
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/share', policy: new Policy(Access::Public))]
    public function share(Request $request, string $id): Response
    {
        $this->own($this->gate($request, false), $id);
        $at = $this->store()->share($id, true);
        return self::fresh(Response::json(['id' => $id, 'shared' => $at !== null, 'sharedAt' => $at]));
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/unshare', policy: new Policy(Access::Public))]
    public function unshare(Request $request, string $id): Response
    {
        $this->own($this->gate($request, false), $id);
        $this->store()->share($id, false);
        self::dropWaitingProposal($this->minn->db, $id);
        return self::fresh(Response::json(['id' => $id, 'shared' => false, 'sharedAt' => null]));
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/propose', policy: new Policy(Access::Public))]
    public function propose(Request $request, string $id): Response
    {
        return $this->urChange($request, $id, true);
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/withdraw', policy: new Policy(Access::Public))]
    public function withdraw(Request $request, string $id): Response
    {
        return $this->urChange($request, $id, false);
    }

    /** Propose ($on) or withdraw: the session's own map only (a key is refused before anything else). */
    private function urChange(Request $request, string $id, bool $on): Response
    {
        if (MapKeys::tokenOf($request) !== null) {
            throw new RestError('maps_key_scope', self::UR_WORDS['key'], 403);
        }
        $row = $this->own($this->gate($request, false), $id);
        try {
            $ur = self::changeUr($this->minn->db, $id, $on, $row['shared']);
        } catch (RestError $e) {
            if ($e->errorCode === 'maps_rate') {
                return BuilderAuth::refusal($e);
            }
            throw $e;
        }
        return self::fresh(Response::json(['id' => $id, 'ur' => $ur]));
    }

    /**
     * Propose ($on) a map for Ur or withdraw its waiting proposal; the caller has checked the map is
     * the player's own and not archived ($shared: whether it is shared now). Answers the map's Ur.
     * Refusals as RestError: 409 maps_propose_not_shared, 409 maps_proposal_decided, 429 maps_rate.
     *
     * @return array{state: ?string, proposedAt: ?string, decidedAt: ?string}
     */
    public static function changeUr(Db $db, string $id, bool $on, bool $shared, ?int $now = null): array
    {
        $now ??= time();
        $t = $db->table(BuilderStore::DRAFTS);
        $r = $db->row("SELECT ur_proposed_at, ur_decision, ur_decided_at, ur_changed_at FROM {$t} WHERE id = ?", [$id]) ?? [];
        $ur = self::urRow($r);
        if ($on && in_array($ur['state'], ['proposed', 'accepted'], true)) {
            return $ur;
        }
        if (!$on && $ur['state'] === null) {
            return $ur;
        }
        if ($on && !$shared) {
            throw new RestError('maps_propose_not_shared', self::UR_WORDS['not_shared'], 409);
        }
        if (!$on && $ur['state'] !== 'proposed') {
            throw new RestError('maps_proposal_decided', self::UR_WORDS[$ur['state']], 409, ['state' => $ur['state']]);
        }
        $last = is_string($r['ur_changed_at'] ?? null) && $r['ur_changed_at'] !== '' ? strtotime($r['ur_changed_at'] . ' UTC') : false;
        if ($last !== false && $now - $last < self::UR_COOLDOWN) {
            throw new RestError('maps_rate', self::UR_WORDS['rate'], 429, ['retryAfter' => max(1, self::UR_COOLDOWN - ($now - $last))]);
        }
        $at = gmdate('Y-m-d H:i:s', $now);
        if ($on) {
            // A new proposal (or a declined one proposed again): no decision yet.
            $db->execute("UPDATE {$t} SET ur_proposed_at = ?, ur_decision = '', ur_decided_at = NULL, ur_decided_by = 0, ur_changed_at = ? WHERE id = ? AND state <> 'archived' AND shared_at IS NOT NULL", [$at, $at, $id]);
        } else {
            // Only while it waits: a decision made in the meantime stays.
            $db->execute("UPDATE {$t} SET ur_proposed_at = NULL, ur_changed_at = ? WHERE id = ? AND ur_decision = ''", [$at, $id]);
        }
        return self::urOf($db, [$id])[$id];
    }

    /** Unsharing or archiving takes back a proposal that is still waiting (a decision stays). */
    public static function dropWaitingProposal(Db $db, string $id): void
    {
        $db->execute('UPDATE ' . $db->table(BuilderStore::DRAFTS) . " SET ur_proposed_at = NULL WHERE id = ? AND ur_decision = ''", [$id]);
    }

    /**
     * PURE: a drafts row's ur_* columns as Ur: {state, proposedAt, decidedAt}. A row with no
     * ur_proposed_at was never proposed (or the proposal was withdrawn): state null.
     *
     * @param array<string, mixed> $r
     * @return array{state: ?string, proposedAt: ?string, decidedAt: ?string}
     */
    public static function urRow(array $r): array
    {
        $proposed = is_string($r['ur_proposed_at'] ?? null) && $r['ur_proposed_at'] !== '';
        $decision = (string) ($r['ur_decision'] ?? '');
        $state = !$proposed ? null : (in_array($decision, self::UR_DECISIONS, true) ? $decision : 'proposed');
        $decided = in_array($state, self::UR_DECISIONS, true) && is_string($r['ur_decided_at'] ?? null);
        return ['state' => $state, 'proposedAt' => $proposed ? SaveShape::time((string) $r['ur_proposed_at']) : null, 'decidedAt' => $decided ? SaveShape::time((string) $r['ur_decided_at']) : null];
    }

    /**
     * Each map's Ur: id => {state, proposedAt, decidedAt}.
     *
     * @param list<string> $ids
     * @return array<string, array{state: ?string, proposedAt: ?string, decidedAt: ?string}>
     */
    public static function urOf(Db $db, array $ids): array
    {
        $out = array_fill_keys($ids, self::urRow([]));
        if ($ids === []) {
            return $out;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        foreach ($db->rows('SELECT id, ur_proposed_at, ur_decision, ur_decided_at FROM ' . $db->table(BuilderStore::DRAFTS) . " WHERE id IN ({$marks})", $ids) as $r) {
            $out[(string) $r['id']] = self::urRow($r);
        }
        return $out;
    }

    /**
     * Draft rows with their Ur, and with version and versions for a map that has any (MapVersions).
     *
     * @param list<array<string, mixed>> $drafts
     * @return list<array<string, mixed>>
     */
    public static function withUr(Db $db, array $drafts): array
    {
        $ur = self::urOf($db, array_map(static fn (array $d): string => (string) $d['id'], $drafts));
        $versions = (new MapVersions($db))->lists(array_column($drafts, 'id'));
        return array_map(static function (array $d) use ($ur, $versions): array {
            $list = $versions[(string) $d['id']] ?? [];
            return $d + ['ur' => $ur[(string) $d['id']] ?? self::urRow([])] + ($list === [] ? [] : ['version' => MapVersions::main($list), 'versions' => $list]);
        }, $drafts);
    }

    /**
     * GET me/look: the signed-in character's look, read only (see the class comment). The save's
     * appearance entry and nothing else, so a map maker's Walk can draw it without the whole save.
     */
    #[Route(Method::Get, '/groddle/v1/me/look', policy: new Policy(Access::Public))]
    public function look(Request $request): Response
    {
        $user = $this->minn->user();
        if ($user === null) {
            return self::fresh(Response::json(['signedIn' => false, 'appearance' => null, 'patchHoodie' => false]));
        }
        $db = $this->minn->db;
        $suspended = AdminConsole::banned($db, $user->id) !== null;
        return self::fresh(Response::json([
            'signedIn' => true,
            'appearance' => $suspended ? null : self::lookOf($db, $user->id),
            'patchHoodie' => !$suspended && PatchHoodie::wears($db, $user->id),
        ]));
    }

    /** A character's saved look: the save's appearance entry (JSON text), or null when there is none (or it is past LOOK_MAX). */
    public static function lookOf(Db $db, int $user): ?string
    {
        $data = $db->value('SELECT data FROM ' . $db->table(MultiplayerSave::TABLE) . ' WHERE user_id = ?', [$user]);
        $save = is_string($data) ? SaveShape::decode($data) : null;
        $look = $save?->entries->appearance ?? null;
        return is_string($look) && $look !== '' && strlen($look) <= self::LOOK_MAX ? $look : null;
    }

    #[Route(Method::Get, self::BASE . '/shared', policy: new Policy(Access::Public))]
    public function shared(Request $request): Response
    {
        [$user, $standing] = $this->looker($request);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        $rows = self::listedRows($this->minn, $this->store()->sharedMaps(self::MAX_SHARED));
        $db = $this->minn->db;
        $ids = array_column($rows, 'id');
        $votes = MapVotes::counts($db, $ids);
        $versions = MapVotes::withVotes($db, array_column($rows, 'versions', 'id'));
        $mine = $standing === 'key' ? [] : MapVotes::mine($db, array_column($rows, 'owner', 'id'), $standing, $user, array_map(MapVotes::at(...), $versions));
        $names = (new Characters($db))->namesOf(array_values(array_unique(array_column($rows, 'owner'))));
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id' => $r['id'],
                'title' => $r['title'],
                'author' => ['id' => $r['owner'], 'name' => $names[$r['owner']] ?? ''],
                'basedOn' => $r['basedOn'] === null ? null : ['tsid' => $r['basedOn']['tsid'], 'name' => $r['basedOn']['name']],
                'streets' => $r['streets'],
                'updatedAt' => $r['updatedAt'],
                'votes' => $votes[$r['id']] ?? 0,
                'facts' => $r['facts'] ?? MapFacts::NONE,
            ] + (isset($r['versions']) ? ['version' => $r['version'], 'versions' => $versions[$r['id']] ?? $r['versions']] : []) + (isset($mine[$r['id']]) ? ['mine' => $mine[$r['id']]] : []);
        }
        if ($request->query('sort') === 'top') {
            $out = self::topFirst($out);
        }
        return self::fresh(Response::json(['maps' => $out]));
    }

    /**
     * BuilderStore::sharedMaps' rows whose owner the gate still allows (the maps everyone sees:
     * maps/shared, /maps/), newest shared first.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function listedRows(Seams $minn, array $rows): array
    {
        $owners = [];
        foreach ($rows as $r) {
            $owners[$r['owner']] ??= self::allowedUser($minn, $r['owner']) === 'allowed';
        }
        return array_values(array_filter($rows, static fn (array $r): bool => $owners[$r['owner']]));
    }

    /**
     * PURE: maps with the most votes first; ties keep their order (newest first). Each row has `votes`.
     *
     * @param list<array<string, mixed>> $maps
     * @return list<array<string, mixed>>
     */
    public static function topFirst(array $maps): array
    {
        $order = array_flip(array_keys($maps));
        $keyed = $maps;
        uksort($keyed, static fn (int $a, int $b): int => ((int) ($maps[$b]['votes'] ?? 0) <=> (int) ($maps[$a]['votes'] ?? 0)) ?: $order[$a] <=> $order[$b]);
        return array_values($keyed);
    }

    #[Route(Method::Get, self::BASE . '/guide', policy: new Policy(Access::Public))]
    public function guide(Request $request): Response
    {
        $this->gate($request);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        return self::fresh(Response::json(MapsGuide::guide(StaticRoot::fromSite($this->minn)->dir)));
    }

    #[Route(Method::Post, self::BASE . '/drafts/{id:[a-z0-9-]+}/validate', policy: new Policy(Access::Public))]
    public function validate(Request $request, string $id): Response
    {
        $user = $this->gate($request);
        if (($wait = MapKeys::readWait($this->minn->db, $request)) !== null) {
            return $wait;
        }
        $row = $this->playable($user, $id);
        $labels = [];
        foreach ($row['owner'] === $user ? $this->store()->owned($user) : [] as $d) {
            foreach ($d['id'] === $id ? [] : $d['streets'] as $s) {
                $l = mb_strtolower(trim((string) ($s['label'] ?? '')));
                if ($l !== '' && !in_array($l, $labels, true)) {
                    $labels[] = $l;
                }
            }
        }
        throw new RestError('maps_validate_local', 'Maps are validated with the game repo\'s validator, run on your own machine (the community profile). See /maps/agents.md.', 501, [
            'how' => 'node tools/builder/cli.mjs in a clone of github.com/TinyBitAdventures/groddle-afternoon (public/js/builder/validate.js, profile community), with this context; /maps/agents.md has the command.',
            'context' => [
                'rev' => $row['rev'],
                'profile' => 'community',
                'owner' => $row['owner'],
                'artUsage' => array_diff_key((new MapVersions($this->minn->db))->usage($id, $row['zone']), ['total' => 0]),
                'basedOn' => $row['basedOn'],
                'ownLabels' => $labels,
            ],
        ]);
    }

    /**
     * Why an op may not run on a player's map (an OP_REFUSED key), or null. Checked against the
     * zone as the batch has made it so far, before the op runs; BuilderOps then judges its shape.
     * $own: the art its owner uploaded into this map and may place (BuilderAssets::ownedNames,
     * name => true); every other gz_ name is new art.
     *
     * @param array<string, bool> $own
     */
    public static function allow(\stdClass $zone, mixed $op, array $own = []): ?string
    {
        if (!$op instanceof \stdClass || !is_string($op->op ?? null)) {
            return null;
        }
        $set = ($op->set ?? null) instanceof \stdClass ? $op->set : new \stdClass();
        switch ($op->op) {
            case 'hub.set':
                return 'hub';
            case 'hubmap.set':
                // The map's own region map: its own streets, painted with its own art, no ways out.
                $map = ($op->map ?? null) instanceof \stdClass ? $op->map : null;
                if ($map === null) {
                    return null;
                }
                if (($map->hubs ?? []) !== [] || !self::connectsIn($map->streets ?? null, self::tsids($zone))) {
                    return 'region';
                }
                return property_exists($map, 'bg') && (!is_string($map->bg) || !isset($own[$map->bg])) ? 'new_art' : null;
            case 'edit.add':
            case 'edit.remove':
                return 'edit';
            case 'asset.set':
                $name = is_string($op->name ?? null) ? $op->name : '';
                $asset = $op->asset ?? null;
                if (str_starts_with($name, 'gz_')) {
                    // Their own upload into this map, or taking its row away; its provenance is BuilderAssets::checkZone's.
                    return isset($own[$name]) && ($asset === null || ($asset instanceof \stdClass && ($asset->origin ?? null) === BuilderAssets::PLAYER)) ? null : 'new_art';
                }
                if ($asset !== null && (!$asset instanceof \stdClass || ($asset->origin ?? null) !== 'tinyspeck-cc0')) {
                    return 'new_art';
                }
                return null;
            case 'wardrobe.set':
                // Its name is read out to visitors, so it is held to a title's rules.
                $outfit = ($op->outfit ?? null) instanceof \stdClass ? $op->outfit : null;
                return $outfit !== null && self::titleRefused($outfit->name ?? null) !== null ? 'title' : null;
            case 'journal.set':
                // Its name is read out to visitors too; MapReal judges its shape.
                $j = $op->journal ?? null;
                return $j instanceof \stdClass && self::titleRefused($j->name ?? null) !== null ? 'title' : null;
            case 'item.set':
            case 'badge.set':
            case 'station.set':
            case 'buff.set':
                $own1 = $op->{substr($op->op, 0, -4)} ?? null;
                return $own1 instanceof \stdClass && self::newArtIn([($own1->pic ?? null) instanceof \stdClass ? ($own1->pic->sprite ?? null) : null], $own) ? 'new_art' : null;
            case 'emitter.add':
                return ($op->emitter ?? null) instanceof \stdClass && self::newArt($op->emitter->sprite ?? null, $own) ? 'new_art' : null;
            case 'emitter.set':
                return self::newArt($set->sprite ?? null, $own) ? 'new_art' : null;
            case 'zone.set':
                return property_exists($set, 'title') && self::titleRefused($set->title) !== null ? 'title' : null;
            case 'deco.add':
                return self::newArt(($op->deco ?? null) instanceof \stdClass ? ($op->deco->sprite ?? null) : null, $own) ? 'new_art' : null;
            case 'creature.add':
                return self::newArtIn(BuilderOps::creatureSprites($op->creature ?? null), $own) ? 'new_art' : null;
            case 'gadget.add':
                return ($op->gadget ?? null) instanceof \stdClass && property_exists($op->gadget, 'sprite') && self::newArt($op->gadget->sprite, $own) ? 'new_art' : null;
            case 'gadget.set':
                return property_exists($set, 'sprite') && self::newArt($set->sprite, $own) ? 'new_art' : null;
            case 'creature.set':
                return self::newArtIn(BuilderOps::creatureSprites($set), $own) ? 'new_art' : null;
            case 'deco.set':
                return self::newArt($set->sprite ?? null, $own) ? 'new_art' : null;
            case 'street.set':
                return property_exists($set, 'hubId') && $set->hubId !== self::HUB_ID ? 'hub' : null;
            case 'street.add':
                $row = $op->draftStreet ?? null;
                $s = $row instanceof \stdClass ? ($row->street ?? null) : null;
                if (!$s instanceof \stdClass) {
                    return null;
                }
                if (($s->hubId ?? null) !== self::HUB_ID) {
                    return 'hub';
                }
                foreach (is_array($s->layers ?? null) ? $s->layers : [] as $layer) {
                    foreach ($layer instanceof \stdClass && is_array($layer->decos ?? null) ? $layer->decos : [] as $d) {
                        if ($d instanceof \stdClass && self::newArt($d->sprite ?? null, $own)) {
                            return 'new_art';
                        }
                    }
                }
                foreach (is_array($s->creatures ?? null) ? $s->creatures : [] as $c) {
                    if (self::newArtIn(BuilderOps::creatureSprites($c), $own)) {
                        return 'new_art';
                    }
                }
                foreach ([...(is_array($s->gadgets ?? null) ? $s->gadgets : []), ...(is_array($s->emitters ?? null) ? $s->emitters : [])] as $g) {
                    if ($g instanceof \stdClass && property_exists($g, 'sprite') && self::newArt($g->sprite, $own)) {
                        return 'new_art';
                    }
                }
                $inZone = self::tsids($zone);
                if (is_string($s->tsid ?? null)) {
                    $inZone[] = $s->tsid;
                }
                foreach (is_array($s->signposts ?? null) ? $s->signposts : [] as $post) {
                    if (!self::connectsIn($post instanceof \stdClass ? ($post->connects ?? null) : null, $inZone)) {
                        return 'connect_out';
                    }
                }
                return null;
            case 'signpost.add':
                $post = $op->signpost ?? null;
                return $post instanceof \stdClass && !self::connectsIn($post->connects ?? null, self::tsids($zone)) ? 'connect_out' : null;
            case 'connect.add':
                return self::connectsIn([$op->connect ?? null], self::tsids($zone)) ? null : 'connect_out';
            case 'connect.set':
                return property_exists($set, 'tsid') && !self::connectsIn([(object) ['tsid' => $set->tsid]], self::tsids($zone)) ? 'connect_out' : null;
            default:
                return null;
        }
    }

    /** Whether a sprite is new art the map may not use: a gz_ name that is not its owner's upload into it. @param array<string, bool> $own */
    private static function newArt(mixed $sprite, array $own = []): bool
    {
        return is_string($sprite) && str_starts_with($sprite, 'gz_') && !isset($own[$sprite]);
    }

    /** newArt for any of a creature's pictures (BuilderOps::creatureSprites). @param list<mixed> $sprites @param array<string, mixed> $own */
    private static function newArtIn(array $sprites, array $own): bool
    {
        return array_filter($sprites, static fn (mixed $s): bool => self::newArt($s, $own)) !== [];
    }

    /** @return list<string> */
    private static function tsids(\stdClass $zone): array
    {
        $out = [];
        foreach (is_array($zone->streets ?? null) ? $zone->streets : [] as $row) {
            $t = $row instanceof \stdClass && ($row->street ?? null) instanceof \stdClass ? ($row->street->tsid ?? null) : null;
            if (is_string($t)) {
                $out[] = $t;
            }
        }
        return $out;
    }

    /** Whether every connect in a list (a missing list is none) leads to one of $tsids. @param list<string> $tsids */
    private static function connectsIn(mixed $connects, array $tsids): bool
    {
        if ($connects === null) {
            return true;
        }
        if (!is_array($connects)) {
            return false;
        }
        foreach ($connects as $c) {
            if ($c instanceof \stdClass && !in_array($c->tsid ?? null, $tsids, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The caller, once the gate lets them through (see the class comment): the session's user, or
     * the player whose map key the request carries ($keys false: a key is 403 maps_key_scope).
     */
    private function gate(Request $request, bool $keys = true): int
    {
        if (!$keys && MapKeys::tokenOf($request) !== null) {
            throw new RestError('maps_key_scope', 'A map key cannot share or unshare a map. Do that in the map maker.', 403);
        }
        [$status, $user] = $this->status($request);
        $this->refuseOff($status);
        return match ($status) {
            'allowed' => $user,
            'suspended' => throw new RestError('maps_suspended', AdminConsole::SUSPENDED, 403),
            default => throw new RestError('maps_not_allowed', self::NOT_ALLOWED, 403),
        };
    }

    /**
     * Who may look (the play bundle, maps/shared): anyone while groddle_maps_enabled is on, signed in
     * or not, tester or not (Austin 2026-11-29: "Everyone should be able to vote on maps"); a
     * request with a map key still passes the testers' gate (gate()). Answers the user id (0 for a
     * guest) and their standing for votes: MapVotes::viewer's (signed_out, not_player, suspended,
     * player), or 'key' for a keyed request, which never records a play and never votes.
     *
     * @return array{0: int, 1: string}
     */
    private function looker(Request $request): array
    {
        if (MapKeys::tokenOf($request) !== null) {
            return [$this->gate($request), 'key'];
        }
        if (!self::enabled($this->minn)) {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        [$standing, $user] = MapVotes::viewer($this->minn);
        return [$user, $standing];
    }

    /**
     * access() for this request: a request carrying a map key is judged by the key alone, as its
     * player (MapKeys::caller; 401 maps_key_refused for one that is not live), never the cookie.
     *
     * @return array{0: string, 1: int, 2: ?string} status, user, the key's id
     */
    private function status(Request $request): array
    {
        $key = MapKeys::caller($this->minn->db, $request);
        if ($key === null) {
            return [...self::access($this->minn), null];
        }
        if (!self::enabled($this->minn)) {
            return ['disabled', 0, $key['id']];
        }
        return [self::allowedUser($this->minn, $key['owner']), $key['owner'], $key['id']];
    }

    /** The map key this request was judged by, or null for the session. */
    private function keyId(Request $request): ?string
    {
        return MapKeys::caller($this->minn->db, $request)['id'] ?? null;
    }

    /** Who a write is by in the revision log and on art rows: key:<id> for a keyed one, else the user id. */
    private function author(Request $request, int $user): string
    {
        $key = $this->keyId($request);
        return $key === null ? (string) $user : MapKeys::author($key);
    }

    private function refuseOff(string $status): void
    {
        if ($status === 'disabled') {
            throw new RestError('maps_disabled', 'The map maker is not turned on for this site.', 404);
        }
        if ($status === 'signed_out') {
            throw new RestError('rest_not_logged_in', 'You are not currently logged in.', 401);
        }
    }

    /**
     * A map the caller may play: their own, or a shared one whose owner the gate allows (to anyone,
     * a guest ($user 0) included); not archived. Anything else is 404 (the same answer as a map that
     * is not there).
     *
     * @return array{id: string, title: string, rev: int, state: string, owner: int, basedOn: ?array, shared: bool, zone: \stdClass}
     */
    private function playable(int $user, string $id): array
    {
        $row = $this->store()->find($id);
        if ($row === null || $row['state'] === 'archived' || $row['owner'] <= 0) {
            throw new RestError('maps_not_found', 'You have no map with that id.', 404);
        }
        // A shared map is everyone's to play; an unshared one only its owner's, while the gate lets them make maps.
        $listed = $row['shared'] && self::allowedUser($this->minn, $row['owner']) === 'allowed';
        if (!$listed && ($user <= 0 || $row['owner'] !== $user || self::allowedUser($this->minn, $user) !== 'allowed')) {
            throw new RestError('maps_not_found', 'You have no map with that id.', 404);
        }
        return $row;
    }

    /** A request with art past MAX_ART_BODY. */
    public static function bodyRefusal(): RestError
    {
        return new RestError('builder_too_large', 'Send at most 7 MB a request (as base64): a piece of art and its 3x file of about 5 MB together. Make it smaller, or send it as WebP.', 413, ['maxBody' => self::MAX_ART_BODY]);
    }

    /** The art quota's refusal. @param array{pieces: int, bytes: int} $usage */
    public static function quotaRefusal(array $usage): RestError
    {
        $l = BuilderOps::PLAYER_LIMITS;
        return new RestError('maps_art_quota', 'A map holds at most ' . $l['artPieces'] . ' pieces of your own art and ' . $l['artMB'] . ' MB of it.', 413, ['usage' => $usage, 'artPieces' => $l['artPieces'], 'artMB' => $l['artMB']]);
    }

    /** A 429 when the caller has sent ART_PER_MINUTE uploads in the last minute, else null. */
    private function artRateWait(int $user, ?int $now = null): ?Response
    {
        $now ??= time();
        $db = $this->minn->db;
        $r = $db->row('SELECT COUNT(*) AS n, MIN(created_at) AS first FROM ' . $db->table(BuilderAssets::TABLE) . ' WHERE owner_id = ? AND created_at >= ?', [$user, gmdate('Y-m-d H:i:s', $now - 60)]);
        if ((int) ($r['n'] ?? 0) < self::ART_PER_MINUTE) {
            return null;
        }
        $wait = max(1, 61 - ($now - (int) strtotime(((string) ($r['first'] ?? '')) . ' UTC')));
        return BuilderAuth::refusal(new RestError('maps_rate', 'That is a lot of art at once. Try again in a moment.', 429, ['retryAfter' => $wait]));
    }

    /** The caller's own draft, not archived; anything else is 404. @return array{id: string, title: string, rev: int, state: string, owner: int, basedOn: ?array, shared: bool, zone: \stdClass} */
    private function own(int $user, string $id): array
    {
        $row = $this->store()->find($id);
        if ($row === null || $row['owner'] !== $user || $row['state'] === 'archived') {
            throw new RestError('maps_not_found', 'You have no map with that id.', 404);
        }
        return $row;
    }

    /** A 429 when the caller has made PLAYER_LIMITS writesPerMinute writes in the last minute, else null. */
    private function rateWait(int $user, ?int $now = null): ?Response
    {
        $now ??= time();
        $db = $this->minn->db;
        $r = $db->row('SELECT COUNT(*) AS n, MIN(r.at) AS first FROM ' . $db->table(BuilderStore::REVISIONS) . ' r JOIN ' . $db->table(BuilderStore::DRAFTS) . ' d ON d.id = r.draft_id WHERE d.owner_id = ? AND r.at >= ?', [$user, gmdate('Y-m-d H:i:s', $now - 60)]);
        if ((int) ($r['n'] ?? 0) < BuilderOps::PLAYER_LIMITS['writesPerMinute']) {
            return null;
        }
        $wait = max(1, 61 - ($now - (int) strtotime(((string) ($r['first'] ?? '')) . ' UTC')));
        return BuilderAuth::refusal(new RestError('maps_rate', 'That is a lot of saving at once. Try again in a moment.', 429, ['retryAfter' => $wait]));
    }

    private static function fresh(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'no-store');
    }

    private function store(): BuilderStore
    {
        return new BuilderStore($this->minn->db);
    }
}
