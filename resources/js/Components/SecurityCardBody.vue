<script setup lang="ts">

import { usePage } from '@inertiajs/vue3';

const page = usePage();
</script>

<template>
  <h2 class="h3 mb-4">Security &amp; data handling</h2>

  <p class="mb-2">
    This page states plainly what <em>{{ page.props.appName }}</em> actually protects and what it
    doesn't, rather than making a blanket "everything is end-to-end encrypted"
    claim that wouldn't survive scrutiny. Two different kinds of data live in
    this system, and they get genuinely different treatment.
  </p>

  <p class="text-muted mb-4">
    Source code for all of this is publicly <a href="https://github.com/WentTheFox/When" target="_blank" rel="noopener">available on Github</a>.
  </p>

  <h2 class="h5">
    <span class="badge text-bg-success me-2">True end-to-end encryption</span>
    Connections CRM
  </h2>
  <p class="mb-2">
    Names, notes, custom attributes (including the icon rules you set on
    a field), and sources you store in the
    Connections CRM are encrypted in your browser before they're ever
    sent anywhere. We store only opaque ciphertext blobs and serve them
    back unmodified &mdash; we cannot read this data, at rest, in
    transit, or in a running server process, even if compelled to.
  </p>
  <p class="mb-4">
    The encryption key is derived from your master password entirely
    client-side and never leaves your browser in any form.
  </p>
  <p class="mb-4">
    So that a page reload doesn't ask for your master password again, your
    browser keeps that key in IndexedDB, encrypted under a random key held
    only in your login session on our server. Your master password is never
    stored. The server releases that session key only until your auto-lock
    deadline (15 minutes of inactivity by default, configurable on your Account page, or never), and it is destroyed when you lock the vault,
    sign out, or the deadline passes, which leaves the stored copy
    undecryptable. The server never receives the key you derive from your
    password, only the session key that wraps it. While your vault is
    unlocked, scripts running on this site in your browser can use it,
    exactly as they could before.
  </p>

  <h2 class="h5">
    <span class="badge text-bg-warning text-dark me-2">Ciphertext at rest, not full E2EE</span>
    Calendar URL &amp; computed availability
  </h2>
  <p class="mb-2">
    Your calendar URL is encrypted at rest using a key that lives only
    in the server's runtime secrets &mdash; never committed to source
    control, never stored in the database. That defeats the most common
    real-world threat: someone getting a copy of the source code and
    database together. It is <strong>not</strong> protected against a
    compromised or malicious production server itself, since the
    server has to be able to decrypt the URL to actually fetch your
    calendar.
  </p>
  <p class="mb-2">
    That fetch is unavoidable: computing your free/busy times means
    periodically downloading and parsing your calendar feed, and this
    has to happen on a schedule independent of whether you're logged
    in &mdash; most calendar providers don't let a browser fetch the
    feed directly. The decrypted URL and the raw calendar data are held
    only transiently, in memory, for the duration of that one fetch.
    They are never logged, never written to any table, and never
    included in error reports.
  </p>
  <p class="mb-4">
    The computed result (which times are free, busy, or highlighted) is
    re-encrypted immediately after it's computed, using the relevant
    share link's own key, before it's cached or served to anyone
    viewing your link.
  </p>
  <p class="mb-4">
    The one exception inside the Connections CRM is the optional
    <strong>identifier</strong> attribute type, intended for linking a
    connection to an external service. Identifier values are
    <strong>not</strong> end-to-end encrypted: they're sent to the server
    in plaintext and encrypted at rest with the same server-held key as
    your calendar URL, so the server can read them. Everything else on a
    connection stays end-to-end encrypted. The same applies to the
    <strong>identifier list</strong> type, which can supply the highlight
    words of a connection's share link: its entries are readable by the
    server because it needs them to compute that link's availability. The
    <strong>yes/no</strong> type can likewise drive a share link's
    “bypass do not disturb” switch, and is stored the same way.
  </p>
  <p class="mb-4">
    The <strong>relationship</strong> type records which of your connections are
    related to each other (you can define several, such as Friends or Family). It is
    end-to-end encrypted like any other field: each connection's list of related
    connections is encrypted in your browser with that connection's own key, so the
    server cannot see who is related to whom, or how many. Relationships are listed on
    both sides, so saving one connection also re-encrypts the other's list. The
    dashboard's network graph is drawn in your browser, from the fields you choose in
    Settings, once the vault is unlocked.
  </p>
  <p class="mb-4">
    A custom field's type can be changed later with <strong>Migrate field</strong>,
    and a few of those changes cross this boundary. Turning a text or list field into an
    identifier or identifier list sends its values to the server in plaintext, so from then on
    the server can read them. Turning an identifier list or yes/no field into a list or choice
    field does the opposite: your browser encrypts the values and the server stops holding them
    in plaintext. Every such change is done in your browser, asks you to confirm first, and
    says which direction it goes.
  </p>
  <p class="mb-4">
    An identifier or identifier list field can also be marked as holding
    <strong>VRChat user IDs</strong>. If you connect your own VRCX Headless server
    in Settings, the server reads those IDs, asks your VRCX Headless server for the
    matching VRChat names, profile pictures and the time you've spent in
    the same instances, and keeps the results so totals can build up over
    time. The names, pictures and time together it reports are not end-to-end encrypted: they are stored encrypted
    at rest with the same server-held key, but your VRCX Headless address and API
    key are different: your browser seals them
    with a key from your vault, the server stores only a blob it cannot open, and each time you press "Sync now" your browser sends the key that opens it
    for that one request, which the server forgets afterwards (so that connection syncs only with you present and your vault unlocked, never in the background,
    and losing your master password means entering them again). They are never
    included in your data export. The Discord user ID that VRCX reports for a friend (when VRChat has ever shown one) is stored the same way and shown on
    their VRChat card; you can also pick a custom field for Discord user IDs. If your VRCX key can read
    your private VRChat notes, the server holds each note (encrypted at rest with the server's key, not end-to-end) only until you press
    Import: your browser then appends it to the connection's end-to-end encrypted Notes field and the server keeps just a fingerprint. If you switch on the VRChat friends list, the server also keeps your VRChat friend list (names
    and pictures, encrypted at rest) to show who has no connection yet; the connections themselves
    are only ever created by your browser when you choose to add a friend, so their names stay
    end-to-end encrypted.
  </p>
  <p class="mb-4">
    If you connect your Discord account in Settings, the access Discord gives it (permission to read your identity and your friends list,
    nothing else) is sealed by your browser with a key from your vault, so the server stores only a blob it cannot open on its own. When you press
    "Sync now" your browser sends the key that opens it for that one request, the server fetches your friends (pending friend requests
    are ignored) and forgets the key; there is no background sync, and losing your master password means connecting again. One caveat: Discord's redirect lands
    on the server, so right after you connect the fresh tokens wait there for a few minutes, encrypted with the server-held key, until your browser seals them.
    The friends and blocked users the server has seen
    (their Discord user IDs, names, your own nicknames for them and avatars) are not end-to-end encrypted: they are stored encrypted at rest
    with the same server-held key, and the tokens are never included in your data export. As with VRChat friends, only
    your browser creates a connection or adds a Discord user ID to one, when you choose, so connection names stay
    end-to-end encrypted. Discord does not give that access your block list, so you can import blocked users from a copy of your
    Discord relationships list that you paste in: your browser reads it and sends only the user IDs of the blocked ones, and the server looks each one
    up slowly in the background through the same bot credential, so nothing else you paste reaches the server. They are offered
    like friends, flagged as blocked, and never turned into connections without your choice. Disconnecting revokes the access at Discord and forgets the tokens.
    A connection's Discord card can also ask Discord about one user ID you put on it, using the server's own Discord bot
    credential (not your account): Discord answers with that person's public profile (username, display name, avatar),
    which is stored the same way, encrypted at rest, and never sent anywhere else.
  </p>
  <p class="mb-4">
    Telegram contacts are an optional feature that exists only on servers whose operator set up a small helper service for it, and it is
    <strong>a bigger step than Discord</strong>. Telegram has no "read my contacts only" permission for apps: the only way to read a contact
    list is to be logged in as the account. So if you log in to Telegram in Settings, the server keeps a <strong>session for your whole
    Telegram account</strong>, sealed by your browser with a key from your vault, so the server stores only a blob it cannot open on its own. It is used only to read
    your contact list: when you press "Sync now" your browser sends the key that opens it for that one request, and the server forgets it afterwards. There is no background
    sync, and losing your master password means logging in again. While a sync runs the server can use the session to do anything the account can do, so this is a smaller
    exposure than before, not none. Your phone number, the login code and your two-step verification password
    are sent once, to log in, and are not stored; the helper service itself keeps nothing (it is handed the session for each request and
    hands it back). The contacts the server has seen (Telegram user IDs, names, usernames, phone numbers, a small profile photo, whether you are
    mutual contacts and whether they have Premium) are stored encrypted at rest too, and the session is never included in your data export. As with
    Discord, only your browser creates a connection or adds a Telegram user ID to one, when you choose, so connection names stay end-to-end
    encrypted. Disconnecting logs the session out at Telegram and forgets it, and you can also end it any time from Telegram's own Devices list.
  </p>
  <p class="mb-4">
    Steam friends start with "Sign in through Steam", which only tells us your SteamID (no password is shared), and work with <strong>your own Steam Web API key</strong>, which you create at Steam and paste into Settings. A key cannot log in as you
    or change anything on your account; it only reads what Steam shows publicly, and only if your friends list is public. Your browser seals the key
    with a key from your vault, so the server stores only a blob it cannot open on its own, and uses it only to read your friends list: when you press "Sync now" your browser
    sends the key that opens it for that one request, and the server forgets it afterwards. There is no background sync, and losing your master password means
    entering the key again. The key is never shown again and is never included in your data export; revoking it at Steam stops it working at once. The friends the
    server has seen (SteamIDs, persona names, avatar links and the date you became friends) are stored encrypted at rest too. As with the others, only
    your browser creates a connection or adds a Steam ID to one, when you choose, so connection names stay end-to-end encrypted. If you type a Steam profile link or custom name into a connection's Steam ID field, your browser sends the key that opens your sealed API key along with that save, and the server asks Steam for the matching ID. Disconnecting forgets the key.
  </p>

  <h2 class="h5">Account security</h2>
  <p class="mb-2">
    Optional two-factor authentication is available for your login
    &mdash; an authenticator app (TOTP), a passkey, or both, in which
    case you pick whichever you like at each login. Passkeys work the
    way they do everywhere else: your device keeps the private key and
    never shares it; we store only the matching public key, which can't
    be used to log in. You can turn either on from your account's
    security settings.
  </p>
  <p class="mb-4">
    An email address is optional. If you set one, it's only ever used
    to fetch your Gravatar avatar (only an MD5 hash of it is sent to
    Gravatar, never the address itself) and, if you like, as an
    alternate way to log in alongside your name. It's stored
    encrypted at rest, the same as your calendar URL above.
  </p>

  <h2 class="h5">Exporting and deleting your data</h2>
  <p class="mb-2">
    You can download a copy of everything tied to your account from your
    account page, after re-confirming your master password. Some fields
    (your name, your calendar URL, two-factor recovery codes) are included
    in plain text, because the server can already read them day to day —
    the download flags these clearly since they're sensitive on their own
    terms. Your Connections CRM data stays encrypted
    in the download exactly as they're stored; a plaintext instructions
    file explains how to decrypt them yourself, offline, using your master
    password. This is rate-limited to 5 downloads per day.
  </p>
  <p class="mb-4">
    Deleting your account also requires re-confirming your master password,
    logs you out immediately, and is final from your side — there's no way
    to log back in and undo it. We keep the underlying records soft-deleted
    (inaccessible, but not yet erased) for 48 hours before a background
    process permanently deletes them; that window exists purely as an
    internal safety margin, not as a user-facing recovery option.
  </p>

  <h2 class="h5">How your master password works</h2>
  <p class="mb-2">
    You set one master password. It's split, client-side, into two
    independent one-way values using Argon2id with different salts: one
    becomes your login credential (checked by the server the way an
    ordinary password is), the other derives your vault key (which
    never leaves your browser). Knowing one of these values doesn't
    help reconstruct the other without brute-forcing the master
    password itself.
  </p>
  <p class="mb-0">
    If you lose your master password, we cannot recover your Connections
    data for you &mdash; that's the direct consequence of us never
    having the key. Choose something you can actually remember, or use
    a password manager.
  </p>
</template>
