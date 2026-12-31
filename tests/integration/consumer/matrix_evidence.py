"""Bounded, safe structured diagnostics for missing or failed fixture phases."""
import json
from pathlib import Path


def failed_lane(evidence, exit_code, status, *, phase='evidence-validation', error=None):
    evidence = Path(evidence)
    evidence.mkdir(mode=0o700, parents=True, exist_ok=True)
    path = evidence / 'failure.json'
    # Prefer the exact runner phase captured before disposable app cleanup.
    if path.is_file():
        return
    item = {'phase': 'timeout' if exit_code == 124 else phase, 'exit': exit_code, 'status': status}
    if error is not None:
        item['error_kind'] = type(error).__name__
    path.write_text(json.dumps(item, sort_keys=True) + '\n')
