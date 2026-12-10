# Email languages

One JSON file per language: `en.json` is the reference and the fallback for any missing text.

To add a language, copy `en.json` to `<code>.json` (for example `es.json`), set `_meta.name` and translate the
values. Keep the `{placeholders}` as they are.

Admins can also add a language and edit the texts under Settings > Email templates > Languages. Those edits are
stored in `storage/templates/lang/` and win over the files here.

Emails are sent in the language of the instance (`default_language`), unless an admin picks another one for them
in that same tab.
