"""Strict identity for the pinned Linux Chrome for Testing artifact."""
import re


def valid_chrome_version(output: str, expected_version: str) -> bool:
    # Chrome appends CHROME_VERSION_EXTRA from its process environment. The
    # actual pinned binary prints one trailing space when the variable is unset.
    # Only an absent channel label or exactly "stable" is supported.
    if not isinstance(output, str) or re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+', expected_version) is None:
        return False
    if output.endswith('\r\n'):
        output = output[:-2]
    elif output.endswith('\n'):
        output = output[:-1]
    bare = 'Google Chrome for Testing ' + expected_version
    return output in (bare, bare + ' ', bare + ' stable')
