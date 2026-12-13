# Support Portal data-safety contract

This document records the minimum safety boundaries that future work must preserve unless a Human-approved CONTROLLED task explicitly changes them.

## Private conversation visibility

- Anonymous visitors must not read private support conversations or protected attachments.
- A normal customer must not gain access to another customer's topic merely by knowing an ID, slug, public key, attachment ID, REST route or direct URL.
- Topic owners may access their own support conversations according to the active storage mode and category-access policy.
- Staff access must be capability-based; broad WordPress roles or authentication alone must not silently become support-data authority.
- Customer/profile surfaces must remain restricted to explicitly authorized support capabilities.

## Authorization

- Sensitive actions require both the appropriate WordPress capability/relationship check and the relevant nonce/request validation where the transport supports state change or private resource delivery.
- Category access codes and role-based access are authorization inputs, not presentation-only preferences.
- Alternative entry points (REST, admin-post, native comments/posts, direct attachment URLs, shortcodes and dedicated routes) must not bypass the portal's visibility rules.

## REST and native WordPress surfaces

The plugin intentionally uses native WordPress posts/comments in one storage mode, while core REST controllers do not understand portal privacy semantics. Changes to REST routing, post/comment exposure, media/search/users visibility or comment writes are therefore CONTROLLED.

Do not weaken current fail-closed restrictions without an explicit replacement contract and negative tests.

## Storage modes

The two supported storage modes are independent sources of support conversation data:

- WordPress posts/comments;
- isolated plugin tables.

Switching the configured mode must not implicitly migrate, merge, rewrite or delete the inactive dataset unless a separately approved migration task explicitly defines rollback and failure behavior.

A first-time or deferred site needs an explicit wizard submission to enable its portal. Check published URLs against the proposed mode before saving a mode switch. The setup scan offers review links for likely starter content and does not delete it.

New isolated topics use a dedicated taxonomy with no attachment to WordPress posts, public archive or REST exposure. Category codes and roles control intake and category choices. They do not grant access to conversations owned by other users. An isolated access policy must match its term's parent, and every ancestor must have a valid policy. A missing or mismatched policy fails closed. Post categories previously referenced by isolated topics are retained as historical assignments. Removing a support category leaves the topic and replies intact.

Schema/upgrade changes are CONTROLLED. Preserve existing data on failed or partial upgrade paths and avoid creating destructive cleanup as a side effect of ordinary activation/configuration.

Isolated reply moderation adds an approved, pending, or spam state independent of Trash. Portal conversations and counts include approved replies on active topics only. A rollback after using moderation must still enforce this rule. Keep the isolated portal unavailable if recovery temporarily requires a build that predates schema version 4.

Isolated lifecycle actions use the latest approved, non-trashed reply on an active topic. A manual reopen establishes a reply watermark, so older activity, including a reply later restored from Trash or moderation, cannot close a reopened topic. Keep the parent-row synchronization between reply creation and automatic resolution. The automatic close also compares the saved policy in the same database statement. If recovering with an earlier build, leave isolated lifecycle automation disabled until topics reopened during the rollback have been reviewed.

Reminders carry a generic portal link and no conversation text. A closing warning goes only to the current owner, and a follow-up uses the configured isolated admin mailbox. A reply can receive a reminder only under the policy generation active when it was created. Claim that generation before transport. A known failure may restore the generation by releasing its own claim for retry. Preserve claims for accepted or uncertain sends.

## Protected attachments

- Support attachments must remain private from unauthorized direct access.
- Authorization to stream a protected file must be derived from the related support topic/reply and current user authority, not from possession of the attachment URL alone.
- Public site media such as the site icon/logo must not become private merely because it is accidentally related to support content.
- Path/variant selection must stay within the intended attachment file family; do not permit arbitrary filesystem traversal.
- Attachment deletion is destructive. Delete only attachment identities actually owned by the support object being deleted, and keep unrelated Media Library files outside the deletion authority.

Isolated attachments use an explicit manifest on the owning topic or reply, with bytes stored outside the web root in the site's isolated attachment directory. The isolated file route requires current topic visibility, current storage mode, and an approved non-trashed reply for reply attachments. Pending, spam, trashed, and cross-topic files fail closed. The manifest is published with the conversation insert. Failed staging may only clean files generated by the current request, and an uncertain database write must preserve any bytes the new row might reference.

Any change to upload destination, direct-access protection, byte-range streaming, image variants, ownership resolution, cleanup or deletion is CONTROLLED.

## Notifications and private disclosure

Support emails can disclose topic titles, message previews, participant names and links. Recipient-selection changes are privacy-sensitive.

- Do not send private conversation content to an address that is not authorized by the current notification contract.
- Avoid duplicate/replayed notification sends where current idempotency markers exist.
- Template/presentation-only email changes may be STANDARD only when recipients, triggers and disclosed data are unchanged.

Isolated notification events are stored with the originating topic or reply at creation. The worker freezes recipient fingerprints before sending and checks current visibility, capability, mode and configuration before each delivery. An in-flight recipient is suppressed if the process stops before it can record a known outcome. Only an explicit transport failure can be retried.

## Authentication and password flows

Login, registration, lost-password and reset-password routing are CONTROLLED whenever behavior or authorization changes. Presentation-only changes may remain STANDARD only when transport, tokens, identity resolution and redirect authority are unchanged.

## Destructive cleanup and uninstall

Existing uninstall behavior intentionally removes plugin settings/scheduled hooks/capabilities while retaining support conversations, users, categories, attachments and isolated support tables to avoid accidental data loss.

An isolated permanent deletion requires both support management capabilities, an explicit confirmation, and a nonce bound to the exact confirmed Trash selection and each row’s Trash generation. A selection change requires a fresh confirmation. It marks the confirmed rows pending before removing any owned file. Pending rows cannot be restored, and the admin Trash can retry interrupted cleanup. For a topic, remove replies and parent in one database statement on transactional tables. Shared files and native Media Library records stay outside the cleanup authority.

Complete pending purges before a runtime rollback. If recovery requires a build older than schema version 7 while a purge is pending, keep the isolated portal unavailable until a purge-aware build can finish. Earlier builds can restore Trash without accounting for deleted bytes.

Isolated export requires the separate export capability as well as view-all authority. Stream the content directly to the authorized browser with no-store headers. The export includes moderation and Trash data while excluding pending purges, internal route/file keys, mail state, file contents and separate account email fields. A failed read marks the output incomplete.

Do not broaden uninstall or cleanup deletion without explicit Human-approved destructive-data semantics, rollback/recovery analysis and strong negative tests.

## Evidence expectations

For CONTROLLED changes, validation should emphasize the negative space around the changed boundary. Depending on scope, exercise representative combinations of:

- anonymous user;
- topic owner;
- unrelated authenticated customer;
- support staff with the relevant capability;
- native versus isolated storage;
- direct versus alternate transport.

Do not claim a runtime combination was tested when only source/static characterization was executed. Foundation source-characterization tests preserve current structural guards; focused runtime regression coverage should be added as real tasks touch each boundary.
