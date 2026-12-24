#!/usr/bin/env python3
"""
Rally Hub RFID bridge: runs on the small computer (Raspberry Pi) next to the UHF RFID reader at a
flying finish, and sends every tag read to Rally Hub (api/rfid_read.php) with the exact time.

  python3 rfid_bridge.py --server https://tracking.rally-hub.app --reader finish-1 --key KEY --tcp 192.168.1.200:6000
  python3 rfid_bridge.py ... --serial /dev/ttyUSB0 --baud 115200
  some_reader_program | python3 rfid_bridge.py ... --stdin
  python3 rfid_bridge.py ... --demo 03,4,12        (test without a reader: pretends those stickers pass)

Input: the reader must give tag reads as text, one per line, with the tag number (EPC, 24+ hex digits)
and, if it has it, the signal strength, e.g.  "E28011702000020E8B9A0902,-52"  or JSON {"epc":..,"rssi":..}.
Most readers do this in their "auto / continuous read, text output" mode or through their own program
(pipe it in with --stdin). Readers that only speak a binary protocol need that protocol added here.

The time of each read is this computer's clock: keep it right (internet time is on by default on a
Raspberry Pi; a GPS clock is better). Reads that cannot be sent (no internet) are kept and sent later.
Only the Python standard library is needed (--serial also needs: pip install pyserial).
"""
import argparse, json, os, re, socket, sys, threading, time, urllib.request, collections, random

EPC_RE = re.compile(r'\b([0-9A-Fa-f]{24,64})\b')
RSSI_RE = re.compile(r'(-\d{2,3}(?:\.\d)?)')

def parse(line):
    line = line.strip()
    if not line: return None
    if line.startswith('{'):
        try:
            j = json.loads(line); epc = str(j.get('epc') or j.get('EPC') or '')
            if epc: return {'epc': epc, 'rssi': j.get('rssi'), 'antenna': j.get('antenna') or j.get('ant')}
        except ValueError: pass
    m = EPC_RE.search(line)
    if not m: return None
    rest = line[m.end():]
    r = RSSI_RE.search(rest)
    return {'epc': m.group(1).upper(), 'rssi': float(r.group(1)) if r else None}

class Sender:
    def __init__(self, a):
        self.url = a.server.rstrip('/') + '/api/rfid_read.php'
        self.reader, self.key = a.reader, a.key
        self.q = collections.deque(); self.lock = threading.Lock()
        self.spool = a.spool
        if os.path.exists(self.spool):          # reads that could not be sent last time
            with open(self.spool) as f:
                for l in f:
                    try: self.q.append(json.loads(l))
                    except ValueError: pass
            os.remove(self.spool)
        threading.Thread(target=self.loop, daemon=True).start()

    def add(self, read):
        read['ts'] = round(time.time(), 3)
        with self.lock: self.q.append(read)
        print(time.strftime('%H:%M:%S'), 'read', read['epc'][-8:], read.get('rssi') or '', flush=True)

    def loop(self):
        fails = 0
        while True:
            time.sleep(0.25)
            with self.lock:
                batch = list(self.q)[:500]
            if not batch: continue
            body = json.dumps({'reader_id': self.reader, 'reads': batch}).encode()
            req = urllib.request.Request(self.url, data=body, headers={'Content-Type': 'application/json', 'X-RFID-Key': self.key})
            try:
                with urllib.request.urlopen(req, timeout=5) as r:
                    j = json.loads(r.read() or b'{}')
                if not j.get('ok'): raise RuntimeError(j.get('error'))
                with self.lock:
                    for _ in batch: self.q.popleft()
                if fails: print('connection back, sent', len(batch), 'waiting reads', flush=True)
                fails = 0
            except Exception as e:
                fails += 1
                if fails in (1, 10) or fails % 60 == 0: print('cannot send (' + str(e) + '), keeping', len(batch), 'reads', flush=True)
                with self.lock:
                    with open(self.spool, 'w') as f:
                        for x in self.q: f.write(json.dumps(x) + '\n')
                time.sleep(min(5, fails))

def lines_tcp(addr):
    host, port = addr.rsplit(':', 1)
    while True:
        try:
            with socket.create_connection((host, int(port)), timeout=10) as s:
                print('connected to reader', addr, flush=True); s.settimeout(None); buf = b''
                while True:
                    d = s.recv(4096)
                    if not d: break
                    buf += d
                    while b'\n' in buf or b'\r' in buf:
                        parts = re.split(rb'[\r\n]', buf, maxsplit=1); line, buf = parts[0], parts[1] if len(parts) > 1 else b''
                        yield line.decode('ascii', 'ignore')
        except OSError as e:
            print('reader not reachable (' + str(e) + '), retrying', flush=True); time.sleep(3)

def lines_serial(port, baud):
    import serial
    with serial.Serial(port, baud, timeout=1) as s:
        while True:
            l = s.readline()
            if l: yield l.decode('ascii', 'ignore')

def lines_demo(cars):
    import hashlib
    tags = {c: 'E2801170' + hashlib.md5(c.encode()).hexdigest()[:16].upper() for c in cars}   # same sticker number every run
    print('demo stickers:', json.dumps(tags), flush=True)
    while True:
        for c, epc in tags.items():
            time.sleep(random.uniform(4, 8))
            for i in range(random.randint(3, 8)):         # a pass = several reads, strongest in the middle
                yield '%s,%d' % (epc, -70 + 12 - abs(i - 3) * 4); time.sleep(0.05)

def main():
    p = argparse.ArgumentParser(description='Send RFID tag reads to Rally Hub')
    p.add_argument('--server', required=True); p.add_argument('--reader', required=True, help='a name for this reader, e.g. finish-1')
    p.add_argument('--key', default=os.environ.get('RFID_KEY', ''), help='rfid_key from config/secrets.php (or env RFID_KEY)')
    src = p.add_mutually_exclusive_group(required=True)
    src.add_argument('--tcp'); src.add_argument('--serial'); src.add_argument('--stdin', action='store_true'); src.add_argument('--demo')
    p.add_argument('--baud', type=int, default=115200); p.add_argument('--spool', default=os.path.expanduser('~/.rfid_bridge_unsent'))
    a = p.parse_args()
    if not a.key: sys.exit('Give --key or set RFID_KEY')
    snd = Sender(a)
    lines = lines_tcp(a.tcp) if a.tcp else lines_serial(a.serial, a.baud) if a.serial else lines_demo(a.demo.split(',')) if a.demo else (l for l in sys.stdin)
    for line in lines:
        r = parse(line)
        if r: snd.add(r)

if __name__ == '__main__':
    try: main()
    except KeyboardInterrupt: pass
