=== Support Portal ===
Contributors: yoohw
Tags: customer support, help desk, ticket system, helpdesk, support
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create a private customer support portal with topics, replies, theme shortcodes, and protected attachments.

== Description ==

Support Portal brings private customer support into your WordPress site. Customers sign in to open topics, reply to your team, and track their conversations. Authorized support staff can view and manage customer topics from the portal.

Use a dedicated support area or embed individual forms and topic lists in pages built with your theme. Both storage modes support topic emails, protected attachments, and automatic resolution.

= Customer conversations =

* Private customer dashboards and support topics with replies.
* Search, category filters, open/resolved status filters, and pagination for topic lists.
* Rich-text editing with lists, links, quotes, tables, inline code, and scrollable code blocks. Pasted content is cleaned up while preserving supported structure, visible paragraph breaks, and code text.
* Conversation-style replies: your replies on the right and other accounts' replies on the left.
* Expandable reply history, configurable batch sizes, and WordPress avatars or initials. The full conversation remains readable without JavaScript.
* Built-in login, registration, lost-password, and password-reset screens, with registration subject to the site's settings.

= Access and appearance =

* Dedicated support capabilities for staff and custom roles.
* Customers can access their own topics; customer profiles are restricted to authorized support staff.
* Category access controlled by user role or access code.
* Configurable portal colors, fonts, labels, documentation link, and site identity.
* Frontend dates and times can follow site settings or each visitor’s browser locale and timezone, with a site-formatted fallback.
* Responsive portal layouts and an optional YoOhw footer credit, disabled by default.
* First-run setup guidance to help choose the appropriate storage mode.

= Isolated support administration =

* Browse, search, and filter isolated conversations under **Support topics > All topics** in wp-admin. Authorized staff can edit topics, moderate replies, reply from wp-admin, and manage Trash.
* Manage dedicated support categories with access-code or role-based rules under **Support topics > Categories**.
* Export isolated conversation records as JSON with the appropriate permissions, or permanently delete trashed content after confirmation.

= Attachments, email, and automation =

* Optional email notifications for new topics and replies in either storage mode, with sender settings and a sample preview and test.

* Protected image, video, and ZIP attachments stored outside the web document root and delivered through authorization checks.
* Separate upload switches for new topics and replies, with configurable file counts, sizes, allowed file groups, and previews or download links.
* Support follow-up and topic-closing reminders with configurable timing.
* Automatic topic resolution after a configurable period without a customer response to the latest support reply.
* Shared Working days for auto-resolve and reminders, with timers and actions paused on unselected weekdays according to the WordPress timezone.

= Two storage modes =

**Isolated support storage:** Topics and replies use dedicated plugin database tables, created only after this mode is selected and saved. The portal runs under `/support/`, while ordinary site content continues to use your theme. Choose this mode for an existing website, store, or community where support should stay separate from WordPress posts and comments.

**WordPress posts and comments:** Topics use WordPress posts and replies use comments. Choose this mode for a new or dedicated support installation. The site homepage becomes the portal dashboard, and standard WordPress pages can also use the plugin UI. Protected uploads, topic notifications, reminders, and auto-resolve are available in this mode.

Switching modes does not migrate or delete either dataset. Each dataset remains in its original storage system. Choose the appropriate mode before putting the portal into regular use.

For isolated storage, add a dedicated category under **Support topics > Categories** before accepting new topics. Choose **Access method** to use an access code or WordPress user roles. Child categories also apply the rules of their parents. Existing isolated topics keep their original category assignments until a support manager changes them.

= Use support components with your theme =

Add a Shortcode block to a regular WordPress page:

* `[yoohw_post_form]` — New support topic form.
* `[yoohw_support_topics]` — Authorized topic list with search, filters, and pagination.
* `[yoohw_login_form]` — Login form.
* `[yoohw_lost_password_form]` — Password recovery form.

Topic details and replies open in the dedicated portal. See the FAQ for theme setup and caching requirements.

== Installation ==

1. Install Support Portal from Plugins > Add New, or upload the plugin ZIP, then activate it.
2. Open **Plugins > Installed Plugins > Support Portal > Run setup**. Review any URL conflicts shown for each mode and choose a storage mode. If you choose isolated storage, the next step links to Support Portal settings and to the category editor. Add an available support category with an access method to finish setup.
3. Open Settings > Support Portal > General to configure appearance, support features, and topic lifecycle settings.
4. Review the Emails tab and verify that your hosting supports private attachment storage if you need uploads.
5. Create or assign customer and staff accounts. Configure support capabilities and category access as needed.
6. Optionally add the support shortcodes to theme pages and exclude those pages from caches.
7. Test the customer and staff experience, attachment access, and email delivery before opening the portal to users.

== Frequently Asked Questions ==

= Who can read support conversations? =

Customers can view their own topics, subject to category-access rules. Staff access depends on the plugin's dedicated support capabilities. Custom roles can be granted the capabilities they need. Customer profiles are restricted to authorized support staff.

= Can I switch storage modes later? =

Yes, but switching does not migrate, merge, or delete conversations. The portal reads and writes the selected dataset, while the other dataset remains in place. Isolated support tables are created only after isolated storage is selected and saved.

= What attachment options are available? =

In either storage mode, enable uploads separately for new topics and replies. Both upload switches are off by default in isolated storage. Set 1–20 files per submission, 1–1024 MB per file, and permitted image, video, or ZIP groups. WordPress and PHP limits may reduce the effective upload size. Selecting no file groups disables new uploads.

Choose image/video previews or download links only for existing attachments. Disabling uploads or removing an allowed group does not delete or hide existing files or change their protected download permissions.

= How are attachments protected? =

New support attachments and generated image variants are stored outside the public uploads path and served through an authorization check. Isolated storage previews originals and stores no Media Library records. Isolated uploads require PHP Fileinfo. Their private storage directory is outside the web document root. Downloads require authorization for the related conversation. PHP must be able to write to the private directory, and the plugin must be able to verify the storage location; uploads are rejected when verification fails.

The hosting operator must ensure that aliases, other virtual hosts, symlinks, or CDN mappings do not expose this directory. Include it in private backups. See `inc/attachment-storage.md` in the plugin for hosting requirements and configuration.

Existing files from 1.0.0 need an explicit securing step. Activation does not move or delete files; follow the Upgrade Notice before upgrading.

= How do email notifications work? =

In Settings > Support Portal > Emails, configure the sender, administrator recipient, and notifications for new topics and replies. Isolated storage has separate switches, off by default. Its emails link to the conversation without including the title or message text. Notifications to previous participants in isolated storage require current permission to view the topic.

Isolated new-topic and new-reply notifications run through WordPress cron. A known send failure is retried after 15 minutes, up to three times per recipient. An accepted or uncertain send is not replayed automatically. Both storage modes support follow-up and closing warnings timed on their own Working days selected under General.

Save settings before using the fixed-sample preview and test email. An accepted test confirms only that the mail transport accepted the message, not inbox delivery.

Support notifications use the portal email template. In WordPress posts/comments mode, you can also apply that template to other WordPress emails; this option is enabled by default. Topic notification switches do not disable registration or password-reset emails.

= When are topics automatically resolved? =

In WordPress posts/comments storage, the default is 48 hours after the latest support reply without a customer response. In isolated storage, auto-resolve and both reminders are off by default. Change this duration under General, or enter 0 or leave it empty to disable auto-resolve. Working days, in the same section, defaults to all seven days. Unselected weekdays pause auto-resolve and reminder timers and prevent these actions from running. Selected days count in full using the WordPress timezone; immediate topic/reply notifications are unaffected. Select at least one working day. Resolving a topic also closes replies.

In isolated storage, support follow-up applies after the latest approved customer reply. The closing warning goes to the topic owner after the latest approved support reply. Enabling reminders applies to new replies. If WordPress cron misses a warning window, an overdue topic can close without a warning. Reopening a topic manually requires a newer reply before another reminder or automatic resolution.

A closing warning must be earlier than the auto-resolve duration. Disabling email does not disable auto-resolve. Changes apply to existing open topics, so shortening the duration, changing working days, or re-enabling auto-resolve can resolve overdue topics on a later working-day background run. Resolved topics are not reopened automatically. Background processing depends on WordPress cron, so timing may vary with the site's cron setup.

= How do I export or permanently delete isolated support data? =

In Support topics, **Export topics and replies (JSON)** downloads isolated conversation records for an administrator or another staff member explicitly granted export and view-all permission. The export includes messages, moderation, and Trash, so keep the file private. It contains conversation data without attachment bytes and skips deletions already pending. The JSON `complete` field reports whether the export finished reading the available records.

Users with both support viewing and management permissions can use **Delete Permanently** on a trashed topic or reply. **Empty Trash** applies to the topic Trash or to trashed replies within the current topic. Review the exact selection and confirm before submitting. Each Empty Trash confirmation covers up to 500 items. Deleting a topic also deletes its replies and the files owned by the conversation. If cleanup is interrupted, retry it from Trash.

= Can visitors see dates and times in their own timezone? =

Under General, Frontend date & time defaults to Site settings, using the WordPress date/time formats and timezone. Choose Visitor’s browser to format portal dates and reply times using each visitor’s browser locale and timezone, in either storage mode. Conversation pages identify the timezone; hover or focus a timestamp for the full date, timezone and UTC offset. Date-only displays stay date-only, and expanded older replies use the same format.

Browser formatting requires JavaScript; site-formatted text remains the fallback. Browser locale controls the available date order and 12/24-hour convention and may differ from custom operating-system formats. Working days, auto-resolve, reminders, emails and wp-admin continue to use the site settings. No visitor timezone preference is stored or sent to the server.

= Can I change reply history and topic list sizes? =

Yes. Configure reply collapsing, the number of replies shown initially and per expansion (1–100), and topics per page (1–100). Defaults are five replies per batch and eight topics per page. Topic page size also applies to embedded lists and customer profiles.

Choose WordPress avatars or initials only. WordPress avatar visibility is respected, and initials are the fallback when an avatar is unavailable.

= How do I embed support components in my theme? =

Create a regular WordPress page with a slug outside portal routes such as `/support/`, `/topics/`, `/new/`, or `/login/`, then add a shortcode listed above. Use one copy of each shortcode per page, and place login and lost-password forms on separate pages.

In WordPress posts/comments storage, disable "Render standard WordPress pages with the plugin UI" and use pretty permalinks for theme pages. The homepage remains the portal dashboard. In isolated storage, regular pages already use the theme. Topic details, replies, and successful topic submissions continue to open the dedicated portal.

Exclude all shortcode pages from page, CDN, and fragment caches, including for guests. The plugin sends no-cache signals, but upstream caches can respond before WordPress runs. Page builders must render shortcodes server-side before footer scripts. See `docs/theme-shortcodes.md` in the source repository for detailed integration guidance.

= Does YoOhw receive support conversations or attachments? =

No. Support Portal does not transmit support conversations, attachments, or account data to YoOhw. Email notifications are sent through your site's configured WordPress mail transport to the relevant recipients.

= What happens when I uninstall the plugin? =

The plugin removes its settings, scheduled hooks, and custom capabilities. Support conversations, attachments, users, categories, and isolated support tables are intentionally retained to reduce the risk of accidental data loss. Private attachment files and recovery copies also need to be covered by your own retention policy.

= Where can I find the full release history? =

The latest release is listed below. The full changelog, including older versions and release dates, is included as `changelog.txt` in the plugin package.

== Privacy ==

Support data can include account identifiers, names, message content, timestamps, categories, status, and uploaded files. Conversations and files are stored on your WordPress site. Notifications may include conversation details and links, processed through your configured mail transport.

The plugin adds suggested text to the WordPress privacy-policy guide. Site owners are responsible for access policies, retention, private backups, and verified export or erasure requests.

== External Services ==

No YoOhw account or external help desk service is required. Support Portal does not send support data to YoOhw or provide its own external mail service. If your WordPress mail transport uses an external provider, notification content is processed through that provider.

When WordPress avatars are enabled, WordPress may request avatars from Gravatar or a configured avatar provider. Choose initials only to avoid avatar requests in conversation replies.

An optional documentation URL is a normal outbound link and does not send support conversation content to its destination.

== License ==

Support Portal is licensed under the GNU General Public License v2.0 or later. See `license.txt` for the full license text.

Third-party components and their license notices are documented in `third-party-licenses.txt`.

== Screenshots ==

1. Search and filter your support topics by status or category, and see reply counts at a glance.
2. Follow a private conversation with clearly labeled customer and support replies.
3. Create a support topic on mobile with a rich-text editor and file attachments.
4. Open guides, review your topics, or start a new request from the portal dashboard.
5. Choose whether to show the Site Icon in email headers, then preview or test the template from WordPress settings.
6. See the Site Icon beside the site name and title in a support reply notification.

== Changelog ==

= 1.2.0 =
Release date: Dec 13, 2026

* Choose a storage mode in the setup wizard with URL conflict warnings for each option. In isolated mode, the wizard guides you through creating the first support category and links to portal settings. You can resume setup later and review sample content individually.
* Manage isolated conversations in wp-admin under Support topics. Search and filter topics, edit them or use Quick Edit, resolve or reopen in bulk, and read, write, edit, or moderate replies in the conversation timeline. Topics and replies can be moved to Trash and restored.
* Set up dedicated support categories in isolated mode. Choose an access code or WordPress user roles and apply parent-category rules to child categories. Existing topic assignments are retained. Post categories show Support Portal access fields in WordPress posts/comments mode.
* Send optional isolated-topic and reply notifications with private conversation links. Failed deliveries can retry, and successful sends are tracked to avoid duplicates.
* Set Working days, follow-up reminders, customer closing warnings, and auto-resolve for isolated topics. Working days can also appear on the new-topic form.
* Enable private uploads for new isolated topics and replies. Set file limits and choose previews or download links. File delivery checks access to the related conversation.
* Export isolated topics and replies as JSON with the appropriate permissions. Delete trashed topics or replies permanently, or use Empty Trash, after reviewing and confirming the selection.
* See reply counts and jump to the latest reply from isolated topic lists. Authorized staff can also see customer join dates and conversation statistics.
* Improve spacing in the isolated reply editor and keep Support Portal settings accessible when dedicated portal mode is off.

== Upgrade Notice ==

= 1.2.0 =
For isolated storage, add a category under Support topics > Categories and set its access method to accept new topics after updating. Existing topics and replies are retained.

= 1.1.4 =
If you previously secured a legacy support attachment that has WordPress-generated companion files, rerun `wp ysp attachments secure <id>` for that attachment in WordPress posts/comments mode to relocate any remaining companions.

= 1.1.0 =
Before upgrading from 1.0.0, block public access to old support files and relocate owned attachments with `wp ysp attachments secure <id>`. New uploads require verified private storage. Back up files/database and follow `inc/attachment-storage.md`; activation does not migrate files.
