# Chat

Rooms, direct messages and small groups for an Estuaries site: search, attachments, reactions, threads and GIFs, with message text and file names stored encrypted and a Records Officer screen for legal holds.

## Installing

From Modules Admin, add Chat and turn it on. That first build creates its
tables and roles, registers its nightly retention job with Core Cron, and
creates a `/chat` page open to every signed-in user — nothing else to set
up, and the defaults work with nothing changed.

- **`[Chat] Admin`** and **`[Chat] Room Creator`** are granted on the usual
  role screens. A Super User or an Admin already administers Chat, as for
  every module.
- **Chat's own settings** (who may start a direct message, how long
  messages are kept, GIF search) are on its Settings screen, linked beside
  Chat in Modules Admin and from the chat page's ⋯ menu for a chat admin.
- **GIF search** is off until you also add a GIPHY API key under
  **Admin → Integrations**; see GIPHY's own terms before applying for a
  production key.
- **Records Officer** — who may export any conversation, direct messages
  included, for a legal hold — is granted only by a Super User, on its own
  screen under Chat's manage pages.

A user guide is built in: **Help**, in the chat page's own ⋯ menu, and in
the welcome email sent to anyone given the Admin or Room Creator role.
