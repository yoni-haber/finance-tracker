"""Fail when added executable PHP lines in app/ are missing test coverage."""

from pathlib import Path
import re
import subprocess
import sys
import xml.etree.ElementTree as ET


def git(*args):
    return subprocess.check_output(["git", *args], text=True)


def changed_lines(base):
    diff = git("diff", "--unified=0", "--no-color", "--diff-filter=AMR", base, "--", "app/")
    changes = {}
    for line in diff.splitlines():
        if line.startswith("+++ b/"):
            current = changes.setdefault(line[6:], set())
        elif line.startswith("@@ "):
            start, count = re.search(r"\+(\d+)(?:,(\d+))?", line).groups()
            current.update(range(int(start), int(start) + int(count or 1)))
    for name in git("ls-files", "--others", "--exclude-standard", "--", "app/").splitlines():
        changes[name] = set(range(1, len(Path(name).read_text().splitlines()) + 1))
    return {name: lines for name, lines in changes.items() if name.endswith(".php") and lines}


base, report = sys.argv[1:]
changes = changed_lines(base)
checked = 0
failures = []
for file in ET.parse(report).iter("file"):
    path = file.get("name")
    # Sail and the host checkout have different absolute roots.
    name = "app/" + path.rsplit("/app/", 1)[-1] if "/app/" in path else path
    added = changes.pop(name, set())
    for line in file.findall("line"):
        number = int(line.get("num"))
        if line.get("type") == "stmt" and number in added:
            checked += 1
            if int(line.get("count")) == 0:
                failures.append(f"{name}:{number}")

print(f"Checked {checked} changed executable lines")
for name in changes:
    failures.append(f"{name} missing from coverage report")
if failures:
    sys.exit("Missing test coverage\n" + "\n".join(failures))
