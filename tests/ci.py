"""Keep required GitHub checks in sync with CI jobs."""
import json
from pathlib import Path

import yaml

root = Path(__file__).resolve().parents[1]
# BaseLoader preserves the GitHub Actions key "on" as a string.
workflow = yaml.load((root / ".github/workflows/ci.yml").read_text(), Loader=yaml.BaseLoader)
policy = json.loads((root / ".github/rulesets/main.json").read_text())
rules = {rule["type"]: rule["parameters"] for rule in policy["rules"]}
checks = rules["required_status_checks"]
required = [item["context"] for item in checks["required_status_checks"]]
jobs = list(workflow["jobs"].values())

if not required or sorted(required) != sorted(job["name"] for job in jobs):
    raise SystemExit("Required status checks must match the CI job names.")
if len(set(required)) != len(required):
    raise SystemExit("Each required check needs a unique name.")
if any("if" in job or "continue-on-error" in job for job in jobs):
    raise SystemExit("Required jobs must run unconditionally and propagate failures.")
for event in ("pull_request", "merge_group"):
    if workflow["on"].get(event) not in ("", {}):
        raise SystemExit(f"Run CI on every {event} event without path or branch filters.")
if "main" not in workflow["on"]["push"]["branches"]:
    raise SystemExit("Run CI on pushes to main.")
if any(item.get("integration_id") != 15368 for item in checks["required_status_checks"]):
    raise SystemExit("Required checks must originate from GitHub Actions.")
if (policy["target"] != "branch" or policy["enforcement"] != "active"
        or not checks["strict_required_status_checks_policy"]
        or policy["conditions"]["ref_name"] != {"include": ["refs/heads/main"], "exclude": []}):
    raise SystemExit("Require up-to-date pull requests for main.")
print("OK required CI checks match workflow jobs")
