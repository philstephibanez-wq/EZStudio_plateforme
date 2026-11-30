"""Read-only probe using the existing LAB session. No refresh, browser, generation or token logging."""
import json
import os
from pathlib import Path
import time
import urllib.error
import urllib.request

MODEL = 'GPT-6.2-Sol'


def probe(directory, unprotect, opener, now):
    try:
        registration = json.loads((directory / 'registration.json').read_text(encoding='utf-8'))
        record = json.loads(unprotect((directory / 'profile-session.dpapi').read_bytes(), 'Unprotect'))
        if record['registration'] != registration or now() + 60 >= record['expires_at']:
            return 3
        token = record['access_token']
        if not isinstance(token, str) or not token:
            return 3
    except Exception:
        return 3
    try:
        request = urllib.request.Request('https://api.openai.com/v1/models', headers={
            'Accept': 'application/json', 'Authorization': 'Bearer ' + token}, method='GET')
        with opener.open(request, timeout=8) as response:
            if response.status != 200:
                return 2
            raw = response.read(2_000_001)
            if len(raw) > 2_000_000:
                return 3
            data = json.loads(raw)
        models = data.get('models')
        if not isinstance(models, list):
            return 3
        return 0 if any(isinstance(m, dict) and m.get('display_name') == MODEL and m.get('visibility') == 'list' and m.get('slug') for m in models) else 3
    except urllib.error.HTTPError as error:
        try:
            return 2 if error.code in (500, 502, 503, 504) else 3
        finally:
            error.close()
    except (OSError, ValueError, TypeError):
        return 2


def main():
    try:
        import ezs_chatgpt_oauth as oauth
        from ezs_chatgpt_session import protect
        code = probe(Path(os.environ['LOCALAPPDATA']) / 'EZStudioOAuthPOC', protect, oauth.OPENER, time.time)
    except Exception:
        code = 3
    if code == 0:
        print('EZS_PROBE_READY')
    return code


if __name__ == '__main__':
    raise SystemExit(main())
