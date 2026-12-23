"""CloudDrop via curl. Set CLOUDDROP_KEY in the environment."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import time
from urllib.parse import quote

URL = 'https://clouddrop.dono0530.online/api/v1/files'
BLOCK = 8 * 1024 * 1024


def request(query='', headers=(), data=None, output=None):
    key = os.environ.get('CLOUDDROP_KEY', '')
    if not re.fullmatch('cd_[0-9a-f]{64}', key):
        raise SystemExit('Définissez CLOUDDROP_KEY.')
    args = ['curl', '-q', '-fsS', '--max-time', '300', '--config', '-', URL + query]
    config = ('header = "Authorization: Bearer ' + key + '"\n').encode()
    for header in headers:
        args += ['-H', header]
    if data is not None:
        # Keep the key out of the command line. Send the block via stdin.
        import tempfile
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'headers'
            path.write_text('Authorization: Bearer ' + key + '\n', encoding='ascii')
            args[5:7] = ['-H', '@' + str(path)]
            result = subprocess.check_output(args + ['--data-binary', '@-'], input=data)
    elif output is not None:
        with output.open('xb') as stream:
            try:
                subprocess.run(args, input=config, stdout=stream, check=True)
            except BaseException:
                stream.close()
                output.unlink()
                raise
        return
    else:
        result = subprocess.check_output(args, input=config)
    return json.loads(result)


def upload(path):
    size = path.stat().st_size
    if not size:
        raise SystemExit('Fichier vide.')
    transfer = secrets.token_hex(16)
    print('Transfert', transfer, flush=True)
    with path.open('rb') as stream:
        for index in range((size + BLOCK - 1) // BLOCK):
            block = stream.read(BLOCK)
            request(headers=[
                'Content-Type: application/octet-stream',
                'X-Transfer-Id: ' + transfer,
                'X-File-Name: ' + quote(path.name),
                'X-File-Size: ' + str(size),
                'X-Chunk-Index: ' + str(index),
                'X-Chunk-Sha256: ' + hashlib.sha256(block).hexdigest(),
            ], data=block)
    for _ in range(600):
        status = request('?transfer=' + transfer)
        if status.get('complete'):
            return status['response']
        if status.get('state') in ('failed', 'cancelled'):
            raise SystemExit(status)
        time.sleep(2)
    raise SystemExit('Vérifiez le transfert avec la commande status.')


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    commands = parser.add_subparsers(dest='action', required=True)
    commands.add_parser('list').add_argument('--offset', type=int, default=0)
    commands.add_parser('upload').add_argument('path', type=Path)
    commands.add_parser('status').add_argument('transfer')
    download = commands.add_parser('download')
    download.add_argument('id', type=int)
    download.add_argument('path', type=Path)
    args = parser.parse_args()
    if args.action == 'upload':
        print(upload(args.path))
    elif args.action == 'download':
        request('?id=' + str(args.id), output=args.path)
    elif args.action == 'status':
        print(request('?transfer=' + quote(args.transfer)))
    else:
        print(json.dumps(request('?offset=' + str(args.offset)), indent=2, ensure_ascii=False))
