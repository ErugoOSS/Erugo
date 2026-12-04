#!/usr/bin/env python3
"""Build the Discord message for a published GitHub release.

Takes the path to the release as JSON: the "release" object from the
workflow's event payload, or what `gh api repos/{repo}/releases/tags/{tag}`
returns. Writes two step outputs: post (true or false) and payload (the
webhook body as one line of JSON).

The message text comes from a hidden comment in the release notes, which
GitHub doesn't show on the release page:

    <!-- discord
    What to say in Discord.
    -->

With no such comment the post is just the version and a link. Put
<!-- discord: skip --> anywhere in the notes to post nothing. Drafts and
pre-releases are never posted.
"""

import json
import os
import re
import sys

# Erugo's default primary colour, used for the bar down the side of the embed.
COLOUR = 0x589DB6

# Discord allows 4096 characters in an embed description. Stay a little under
# in case it counts some characters differently from Python.
LIMIT = 4000

SKIP = re.compile(r"<!--\s*discord\s*:\s*skip\s*-->", re.IGNORECASE)
# "discord" followed by whitespace, so "<!-- discord: skip -->" doesn't match.
BLURB = re.compile(r"<!--\s*discord\s(.*?)-->", re.IGNORECASE | re.DOTALL)


def build(release):
    """Return (payload, reason). payload is None when nothing should be posted."""
    if release.get("draft"):
        return None, "it is a draft"
    if release.get("prerelease"):
        return None, "it is a pre-release"

    # Notes edited in the GitHub web editor come back with CRLF line endings.
    body = (release.get("body") or "").replace("\r\n", "\n")
    if SKIP.search(body):
        return None, "the notes contain <!-- discord: skip -->"

    embed = {
        "title": f"Erugo {release['tag_name']} is out",
        "url": release["html_url"],
        "color": COLOUR,
    }

    match = BLURB.search(body)
    if match:
        text = match.group(1).strip()
        if len(text) > LIMIT:
            text = text[: LIMIT - 1].rstrip() + "…"
        if text:
            embed["description"] = text
        reason = "posting the Discord blurb from the notes"
    else:
        reason = "no Discord blurb in the notes, posting the version and link only"

    # parse: [] stops an @everyone or @here in the blurb from pinging anyone.
    payload = {"embeds": [embed], "allowed_mentions": {"parse": []}}
    return payload, reason


def main():
    with open(sys.argv[1], encoding="utf-8") as f:
        data = json.load(f)
    release = data.get("release", data)

    payload, reason = build(release)
    tag = release.get("tag_name", "?")
    if payload is None:
        print(f"Not posting {tag}: {reason}.")
    else:
        print(f"Posting {tag}: {reason}.")
        print(json.dumps(payload, indent=2, ensure_ascii=False))

    outputs = [
        f"post={'true' if payload else 'false'}",
        # json.dumps escapes newlines, so this stays on one line.
        f"payload={json.dumps(payload or {}, ensure_ascii=False)}",
    ]
    path = os.environ.get("GITHUB_OUTPUT")
    if path:
        with open(path, "a", encoding="utf-8") as f:
            f.write("\n".join(outputs) + "\n")


if __name__ == "__main__":
    main()
