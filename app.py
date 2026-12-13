import csv
import io
import json
import os
import re
import secrets
import sqlite3
import time
from contextlib import closing
from datetime import datetime, timedelta, timezone
from pathlib import Path

from flask import Flask, abort, g, jsonify, request, send_file, session
from werkzeug.security import check_password_hash, generate_password_hash

ROOT = Path(__file__).resolve().parent
WIB = timezone(timedelta(hours=7))
NAMES = ['Refleksi', 'Pijat tradisional', 'Pijat aromaterapi', 'Pijat shiatsu']


def now():
    return datetime.now(WIB).replace(tzinfo=None, microsecond=0)


def stamp():
    return now().isoformat(timespec='seconds')


def require(condition, message, status=400):
    if not condition:
        abort(status, description=message)


def integer(value, low=0, high=1_000_000_000):
    require(isinstance(value, int) and not isinstance(value, bool) and low <= value <= high, 'Nilai angka tidak valid.')
    return value


def text(value, limit=160):
    require(isinstance(value, str) and 0 < len(value.strip()) <= limit, 'Teks wajib diisi dan tidak boleh terlalu panjang.')
    return value.strip()


def dt(value):
    try:
        result = datetime.fromisoformat(value)
        require(result.tzinfo is None, 'Gunakan waktu WIB tanpa offset.')
        return result.replace(second=0, microsecond=0)
    except (ValueError, TypeError):
        abort(400, description='Tanggal atau jam tidak valid.')


def create_app(db_path=None):
    app = Flask(__name__, static_folder='static', static_url_path='/static')
    data = ROOT / 'data'
    data.mkdir(exist_ok=True)
    secret_path = data / 'session.key'
    if not secret_path.exists():
        try:
            with secret_path.open('x') as f:
                f.write(secrets.token_hex(48))
        except FileExistsError:
            pass
    app.config.update(SECRET_KEY=secret_path.read_text(), DATABASE=str(db_path or data / 'kamalaya.sqlite3'), MAX_CONTENT_LENGTH=64_000,
                      SESSION_COOKIE_HTTPONLY=True, SESSION_COOKIE_SAMESITE='Strict', PERMANENT_SESSION_LIFETIME=timedelta(hours=12))
    with sqlite3.connect(app.config['DATABASE']) as con:
        con.executescript((ROOT / 'schema.sql').read_text())
        con.execute('PRAGMA journal_mode=WAL')

    def db():
        if 'db' not in g:
            g.db = sqlite3.connect(app.config['DATABASE'], timeout=15)
            g.db.row_factory = sqlite3.Row
            g.db.execute('PRAGMA foreign_keys=ON')
        return g.db

    def rows(sql, args=()):
        return [dict(r) for r in db().execute(sql, args).fetchall()]

    def one(sql, args=()):
        r = db().execute(sql, args).fetchone()
        return dict(r) if r else None

    def execute(sql, args=()):
        return db().execute(sql, args)

    def audit(action, details, branch=None):
        execute('INSERT INTO audit(branch_id,user_id,action,details,created_at) VALUES(?,?,?,?,?)',
                (branch, g.user['id'] if g.user else None, action, json.dumps(details, ensure_ascii=False), stamp()))

    def roles(*allowed):
        require(g.user and g.user['role'] in allowed, 'Anda tidak memiliki akses untuk tindakan ini.', 403)

    def branch_access(bid):
        integer(bid, 1)
        require(one('SELECT id FROM branches WHERE id=?', (bid,)), 'Cabang tidak ditemukan.', 404)
        require(g.user['role'] == 'owner' or g.user['branch_id'] == bid, 'Cabang di luar akses Anda.', 403)
        return bid

    def booking(bid):
        b = one('SELECT * FROM bookings WHERE id=?', (bid,))
        require(b, 'Transaksi tidak ditemukan.', 404)
        branch_access(b['branch_id'])
        return b

    @app.before_request
    def before():
        # Restrict Host as well as binding to loopback to prevent DNS rebinding.
        require(request.host.split(':')[0] in ('127.0.0.1', 'localhost'), 'Host tidak diizinkan.', 400)
        g.user = one('SELECT id,name,email,role,branch_id,active,version FROM users WHERE id=?', (session.get('uid', 0),))
        if g.user and (not g.user['active'] or session.get('version') != g.user['version']):
            session.clear()
            g.user = None
        if request.path.startswith('/api/'):
            if request.method != 'GET':
                token = session.get('csrf')
                require(token and secrets.compare_digest(request.headers.get('X-CSRF-Token', ''), token), 'Sesi formulir berakhir. Muat ulang halaman.', 403)
                origin = request.headers.get('Origin')
                require(not origin or origin == request.host_url.rstrip('/'), 'Asal permintaan tidak diizinkan.', 403)
                require(request.is_json, 'Gunakan JSON.', 415)
                require(isinstance(request.get_json(silent=True), dict), 'Data formulir tidak valid.')
                db().execute('BEGIN IMMEDIATE')
            if request.path not in ('/api/bootstrap', '/api/setup', '/api/login'):
                require(g.user, 'Silakan masuk kembali.', 401)

    @app.after_request
    def after(response):
        if 'db' in g:
            if response.status_code < 400:
                g.db.commit()
            else:
                g.db.rollback()
        response.headers.update({'X-Content-Type-Options': 'nosniff', 'X-Frame-Options': 'DENY', 'Referrer-Policy': 'same-origin',
                                 'Cache-Control': 'no-store', 'Content-Security-Policy': "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"})
        return response

    @app.teardown_appcontext
    def close(error):
        if 'db' in g:
            g.db.close()

    @app.errorhandler(Exception)
    def error(exc):
        if 'db' in g:
            g.db.rollback()
        code = getattr(exc, 'code', 500)
        if isinstance(exc, sqlite3.IntegrityError):
            code = 409
            message = 'Data sudah ada atau berubah. Muat ulang sebelum mencoba kembali.'
        elif code == 500:
            app.logger.exception('Request failed')
            message = 'Penyimpanan gagal. Data tidak diubah. Silakan coba kembali.'
        else:
            message = getattr(exc, 'description', 'Permintaan tidak valid.')
        if request.path.startswith('/api/'):
            return jsonify(error=message), code
        return message, code

    @app.get('/')
    def index():
        return app.send_static_file('index.html')

    @app.get('/api/bootstrap')
    def bootstrap():
        session.setdefault('csrf', secrets.token_hex(32))
        return jsonify(setup_required=not one('SELECT id FROM users LIMIT 1'), user=g.user, csrf=session['csrf'], today=now().date().isoformat(), clock=stamp())

    def credentials(payload):
        email = text(payload.get('email')).lower()
        require(re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', email), 'Email tidak valid.')
        pw = payload.get('password', '')
        require(isinstance(pw, str) and 10 <= len(pw) <= 128, 'Password minimal 10 karakter, maksimal 128.')
        return email, generate_password_hash(pw, method='pbkdf2:sha256:600000')

    @app.post('/api/setup')
    def setup():
        require(not one('SELECT id FROM users LIMIT 1'), 'Setup sudah selesai.', 409)
        p = request.json
        email, hashed = credentials(p)
        branches = p.get('branches')
        require(isinstance(branches, list) and len(branches) == 2, 'Isi nama dua cabang.')
        require(text(branches[0]) != text(branches[1]), 'Nama cabang harus berbeda.')
        for name in branches:
            bid = execute('INSERT INTO branches(name) VALUES(?)', (text(name),)).lastrowid
            for i in range(1, 11):
                execute('INSERT INTO rooms(branch_id,name) VALUES(?,?)', (bid, f'Bilik {i:02d}'))
        uid = execute('INSERT INTO users(name,email,password,role) VALUES(?,?,?,?)', (text(p.get('name')), email, hashed, 'owner')).lastrowid
        for name in NAMES:
            for duration in (30, 60, 90, 120):
                execute('INSERT INTO services(name,duration) VALUES(?,?)', (name, duration))
        session.clear()
        session.update(uid=uid, version=1, csrf=secrets.token_hex(32))
        session.permanent = True
        g.user = {'id': uid}
        audit('Setup awal', {'cabang': branches})
        return jsonify(ok=True)

    @app.post('/api/login')
    def login():
        p = request.json
        email = str(p.get('email', '')).strip().lower()[:160]
        key = (request.remote_addr or '') + ':' + email
        attempt = one('SELECT * FROM login_attempts WHERE key=?', (key,))
        require(not attempt or attempt['count'] < 8 or time.time() - attempt['since'] > 300, 'Terlalu banyak percobaan. Coba lagi dalam lima menit.', 429)
        u = one('SELECT * FROM users WHERE email=?', (email,))
        if not u or not u['active'] or not check_password_hash(u['password'], str(p.get('password', ''))[:128]):
            count = attempt['count'] + 1 if attempt and time.time() - attempt['since'] <= 300 else 1
            since = attempt['since'] if count > 1 else time.time()
            execute('INSERT OR REPLACE INTO login_attempts VALUES(?,?,?)', (key, count, since))
            db().commit()
            abort(401, description='Email atau password salah.')
        execute('DELETE FROM login_attempts WHERE key=?', (key,))
        session.clear()
        session.update(uid=u['id'], version=u['version'], csrf=secrets.token_hex(32))
        session.permanent = True
        return jsonify(ok=True)

    @app.post('/api/logout')
    def logout():
        session.clear()
        return jsonify(ok=True)

    def working(u, day):
        ex = one('SELECT kind FROM exceptions WHERE user_id=? AND day=?', (u['id'], day))
        return ex['kind'] == 'masuk' if ex else datetime.fromisoformat(day).weekday() != u['off_day']

    def qualified(u, b):
        start, end = dt(b['planned']), dt(b['block_end'])
        return (u['active'] and u['branch_id'] == b['branch_id'] and working(u, start.date().isoformat()) and
                u['shift_start'] <= start.strftime('%H:%M') and end.strftime('%H:%M') <= u['shift_end'] and
                one('SELECT 1 FROM skills WHERE user_id=? AND service_name=?', (u['id'], b['service_name'])))

    def overlaps(a, b, room=False):
        key = 'room_end' if room else 'block_end'
        return a['planned'] < b[key] and a[key] > b['planned']

    def capacity(candidate, exclude=0):
        # Exact interval assignment for small branch teams; unassigned bookings retain flexibility.
        jobs = rows("SELECT * FROM bookings WHERE branch_id=? AND substr(planned,1,10)=? AND status IN ('menunggu','berlangsung') AND id!=?", (candidate['branch_id'], candidate['planned'][:10], exclude))
        jobs.append(candidate)
        people = rows("SELECT * FROM users WHERE role='terapis' AND active=1 AND branch_id=?", (candidate['branch_id'],))
        options = []
        for b in jobs:
            opts = [u['id'] for u in people if (not b.get('therapist_id') or u['id'] == b['therapist_id']) and qualified(u, b)]
            if not opts:
                return False
            options.append((b, opts))
        options.sort(key=lambda v: (len(v[1]), v[0]['planned']))
        assigned = {}
        attempts = 0

        def solve(i):
            nonlocal attempts
            attempts += 1
            require(attempts <= 50_000, 'Jadwal terlalu kompleks. Pilih terapis tertentu untuk reservasi ini.', 409)
            if i == len(options):
                return True
            b, opts = options[i]
            for uid in opts:
                if all(not overlaps(b, other) for other in assigned.get(uid, [])):
                    assigned.setdefault(uid, []).append(b)
                    if solve(i + 1):
                        return True
                    assigned[uid].pop()
            return False
        return solve(0)

    def queue(bid, day):
        users = rows("SELECT u.*,a.arrived,a.available,a.last_turn FROM users u LEFT JOIN attendance a ON a.user_id=u.id AND a.day=? WHERE u.branch_id=? AND u.role='terapis' AND u.active=1", (day, bid))
        for u in users:
            prev = one('SELECT max(day) AS day FROM attendance WHERE user_id=? AND day<?', (u['id'], day))['day']
            u['previous_count'] = one("SELECT count(*) AS n FROM bookings WHERE therapist_id=? AND status='selesai' AND substr(actual_end,1,10)=?", (u['id'], prev))['n'] if prev else 0
            u['previous_day'] = prev
            u['skills'] = [s['service_name'] for s in rows('SELECT service_name FROM skills WHERE user_id=?', (u['id'],))]
            u['working'] = working(u, day)
            u['busy'] = bool(one("SELECT id FROM bookings WHERE therapist_id=? AND status='berlangsung'", (u['id'],)))
            u.pop('password', None)
        return sorted(users, key=lambda u: (not bool(u['arrived']), u['last_turn'] or '', u['previous_count'], u['arrived'] or '', u['id']))

    @app.get('/api/state')
    def state():
        bid = int(request.args.get('branch', g.user['branch_id'] or 1))
        branch_access(bid)
        day = request.args.get('day', now().date().isoformat())
        try:
            datetime.strptime(day, '%Y-%m-%d')
        except ValueError:
            abort(400, description='Tanggal tidak valid.')
        bs = rows('SELECT * FROM branches' + ('' if g.user['role'] == 'owner' else ' WHERE id=?'), () if g.user['role'] == 'owner' else (bid,))
        data = dict(branches=bs, rooms=rows('SELECT * FROM rooms WHERE branch_id=?', (bid,)), day=day, user=g.user, clock=stamp())
        people = rows('SELECT id,name,email,role,branch_id,active,off_day,shift_start,shift_end FROM users WHERE branch_id=? OR role=\'owner\'', (bid,))
        if g.user['role'] in ('terapis', 'ob'):
            data['people'] = [p for p in people if p['id'] == g.user['id']]
            data['bookings'] = rows("SELECT id,customer,service_name,duration,planned,status,room_id,actual_start,actual_end FROM bookings WHERE therapist_id=? AND substr(planned,1,10)=?", (g.user['id'], day)) if g.user['role'] == 'terapis' else []
            data['exceptions'] = rows('SELECT * FROM exceptions WHERE user_id=?', (g.user['id'],))
            return jsonify(data)
        data.update(people=people, queue=queue(bid, day), services=rows('SELECT * FROM services'),
                    attendance=rows('SELECT a.* FROM attendance a JOIN users u ON u.id=a.user_id WHERE u.branch_id=? AND a.day=?', (bid, day)),
                    exceptions=rows('SELECT e.* FROM exceptions e JOIN users u ON u.id=e.user_id WHERE u.branch_id=?', (bid,)),
                    bookings=rows('SELECT b.*,p.method,p.amount AS paid,p.created_at AS paid_at,p.reference,p.tendered,u.name AS therapist FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id LEFT JOIN users u ON u.id=b.therapist_id WHERE b.branch_id=? AND (substr(b.planned,1,10)=? OR (b.status!=\'dibatalkan\' AND p.id IS NULL)) ORDER BY b.planned', (bid, day)),
                    payments=rows('SELECT p.*,b.customer,b.status,b.service_name,b.duration FROM payments p JOIN bookings b ON b.id=p.booking_id WHERE b.branch_id=? AND substr(p.created_at,1,10)=?', (bid, day)),
                    discounts=rows('SELECT d.*,b.customer,b.price,b.branch_id FROM discounts d JOIN bookings b ON b.id=d.booking_id WHERE b.branch_id=? ORDER BY d.id DESC LIMIT 100', (bid,)),
                    cash=rows('SELECT c.*,u.name AS closer FROM cash c LEFT JOIN users u ON u.id=c.closer_id WHERE c.branch_id=? ORDER BY c.id DESC LIMIT 30', (bid,)),
                    audit=rows('SELECT a.*,u.name AS actor FROM audit a LEFT JOIN users u ON u.id=a.user_id WHERE a.branch_id=? OR (a.branch_id IS NULL AND ?=\'owner\') ORDER BY a.id DESC LIMIT 100', (bid, g.user['role'])))
        data['movements'] = rows('SELECT m.* FROM movements m JOIN cash c ON c.id=m.cash_id WHERE c.branch_id=? ORDER BY m.id DESC', (bid,))
        for c in data['cash']:
            c['calculated'] = c['opening'] + one('SELECT coalesce(sum(amount),0) AS n FROM payments WHERE cash_id=?', (c['id'],))['n'] + one('SELECT coalesce(sum(amount),0) AS n FROM movements WHERE cash_id=?', (c['id'],))['n']
        return jsonify(data)

    @app.post('/api/master')
    def master():
        roles('owner')
        p = request.json
        kind = p.get('kind')
        if kind == 'service':
            price = integer(p.get('price'), 1)
            require(one('SELECT id FROM services WHERE id=?', (p.get('id'),)), 'Layanan tidak ditemukan.')
            execute('UPDATE services SET price=?,active=? WHERE id=?', (price, int(bool(p.get('active', True))), p['id']))
        elif kind == 'branch':
            bid = branch_access(p.get('id'))
            execute('UPDATE branches SET name=? WHERE id=?', (text(p.get('name')), bid))
        elif kind == 'room':
            bid = branch_access(p.get('branch_id'))
            execute('INSERT INTO rooms(branch_id,name) VALUES(?,?)', (bid, text(p.get('name'), 40)))
        elif kind == 'user':
            role = p.get('role')
            require(role in ('owner', 'kasir', 'terapis', 'ob'), 'Peran tidak valid.')
            bid = None if role == 'owner' else branch_access(p.get('branch_id'))
            uid = p.get('id')
            active = int(bool(p.get('active', True)))
            start, end = p.get('shift_start', '11:00'), p.get('shift_end', '20:00')
            require(re.fullmatch(r'(?:[01]\d|2[0-3]):[0-5]\d', start) and re.fullmatch(r'(?:[01]\d|2[0-3]):[0-5]\d', end) and start < end, 'Jam kerja tidak valid.')
            off = integer(p.get('off_day', 6), 0, 6)
            email = text(p.get('email')).lower()
            require(re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+', email), 'Email tidak valid.')
            skill_names = p.get('skills', [])
            require(isinstance(skill_names, list) and all(s in NAMES for s in skill_names), 'Kompetensi tidak valid.')
            if uid:
                u = one('SELECT * FROM users WHERE id=?', (uid,))
                require(u, 'Pengguna tidak ditemukan.')
                require(not (u['role'] == 'owner' and u['active'] and (role != 'owner' or not active)) or one("SELECT count(*) n FROM users WHERE role='owner' AND active=1")['n'] > 1, 'Owner aktif terakhir tidak dapat dinonaktifkan.')
                require(not one("SELECT id FROM bookings WHERE therapist_id=? AND status IN ('menunggu','berlangsung')", (uid,)), 'Selesaikan atau batalkan penugasan aktif sebelum mengubah profil terapis.', 409)
                execute('UPDATE users SET name=?,email=?,role=?,branch_id=?,active=?,off_day=?,shift_start=?,shift_end=?,version=version+1 WHERE id=?', (text(p.get('name')), email, role, bid, active, off, start, end, uid))
                if p.get('password'):
                    _, hashed = credentials(p)
                    execute('UPDATE users SET password=? WHERE id=?', (hashed, uid))
                if uid == g.user['id']:
                    session['version'] += 1
            else:
                email, hashed = credentials(p)
                uid = execute('INSERT INTO users(name,email,password,role,branch_id,active,off_day,shift_start,shift_end) VALUES(?,?,?,?,?,?,?,?,?)', (text(p.get('name')), email, hashed, role, bid, active, off, start, end)).lastrowid
            execute('DELETE FROM skills WHERE user_id=?', (uid,))
            for name in set(skill_names) if role == 'terapis' else []:
                execute('INSERT INTO skills VALUES(?,?)', (uid, name))
            p = {k: v for k, v in p.items() if k != 'password'}
            p['id'] = uid
        elif kind == 'exception':
            uid = integer(p.get('user_id'), 1)
            require(one('SELECT id FROM users WHERE id=?', (uid,)), 'Pegawai tidak ditemukan.')
            day = dt(p.get('day') + 'T00:00').date().isoformat()
            require(p.get('type') in ('izin', 'masuk', 'hapus'), 'Jenis pengecualian tidak valid.')
            require(not one("SELECT id FROM bookings WHERE therapist_id=? AND substr(planned,1,10)=? AND status IN ('menunggu','berlangsung')", (uid, day)), 'Ada penugasan pada tanggal tersebut.', 409)
            execute('DELETE FROM exceptions WHERE user_id=? AND day=?', (uid, day))
            if p['type'] != 'hapus':
                execute('INSERT INTO exceptions VALUES(?,?,?,?)', (uid, day, p['type'], text(p.get('reason'))))
        else:
            abort(400, description='Jenis pengaturan tidak valid.')
        audit('Pengaturan ' + kind, p, p.get('branch_id'))
        return jsonify(ok=True)

    @app.post('/api/attendance')
    def attendance():
        roles('owner', 'kasir')
        p = request.json
        u = one("SELECT * FROM users WHERE id=? AND role!='owner' AND active=1", (p.get('user_id'),))
        require(u, 'Pegawai tidak ditemukan.')
        branch_access(u['branch_id'])
        day = now().date().isoformat()
        require(working(u, day), 'Pegawai libur. Owner dapat membuat pengecualian jadwal.')
        old = one('SELECT * FROM attendance WHERE user_id=? AND day=?', (u['id'], day))
        if old:
            execute('UPDATE attendance SET available=? WHERE user_id=? AND day=?', (int(bool(p.get('available', True))), u['id'], day))
        else:
            execute('INSERT INTO attendance(user_id,day,arrived) VALUES(?,?,?)', (u['id'], day, stamp()))
        audit('Kehadiran', {'pegawai': u['name'], 'tersedia': p.get('available', True)}, u['branch_id'])
        return jsonify(ok=True)

    def check_room(candidate, exclude=0, actual=False):
        room = one('SELECT * FROM rooms WHERE id=? AND branch_id=?', (candidate['room_id'], candidate['branch_id']))
        require(room, 'Bilik tidak ditemukan.')
        if actual:
            require(room['status'] == 'tersedia', 'Bilik belum siap digunakan.', 409)
        jobs = rows("SELECT * FROM bookings WHERE room_id=? AND status IN ('menunggu','berlangsung') AND id!=?", (room['id'], exclude))
        require(not any(overlaps(candidate, b, True) for b in jobs), 'Bilik sudah dipesan pada interval ini.', 409)

    @app.post('/api/bookings')
    def new_booking():
        roles('owner', 'kasir')
        p = request.json
        bid = branch_access(p.get('branch_id'))
        key = text(p.get('request_key'), 80)
        existing = one('SELECT id,branch_id FROM bookings WHERE request_key=?', (key,))
        if existing:
            branch_access(existing['branch_id'])
            return jsonify(id=existing['id'])
        svc = one('SELECT * FROM services WHERE id=? AND active=1 AND price IS NOT NULL', (p.get('service_id'),))
        require(svc and svc['price'] > 0, 'Owner harus mengatur tarif layanan terlebih dahulu.')
        start = dt(p.get('planned'))
        require(start >= now().replace(second=0) - timedelta(minutes=1), 'Waktu reservasi tidak boleh di masa lalu.')
        kind = p.get('kind')
        require(kind in ('reservasi', 'walk-in'), 'Jenis kedatangan tidak valid.')
        end = start + timedelta(minutes=svc['duration'] + (15 if kind == 'reservasi' else 0))
        require(start.hour >= 11 and end.date() == start.date() and end.hour < 20, 'Treatment termasuk buffer harus selesai sebelum pukul 20.00.')
        candidate = dict(branch_id=bid, service_name=svc['name'], planned=start.isoformat(), block_end=end.isoformat(), room_end=(end + timedelta(minutes=5)).isoformat(), therapist_id=p.get('therapist_id') or None, room_id=integer(p.get('room_id'), 1))
        check_room(candidate)
        require(capacity(candidate), 'Kapasitas terapis yang kompeten tidak tersedia. Pilih waktu lain.', 409)
        ident = execute('INSERT INTO bookings(request_key,branch_id,customer,phone,service_id,service_name,duration,price,therapist_id,room_id,planned,block_end,room_end,kind,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        (key, bid, text(p.get('customer')), str(p.get('phone', ''))[:40], svc['id'], svc['name'], svc['duration'], svc['price'], candidate['therapist_id'], candidate['room_id'], candidate['planned'], candidate['block_end'], candidate['room_end'], kind, g.user['id'], stamp())).lastrowid
        audit('Transaksi dibuat', {'id': ident, 'jenis': kind, 'pelanggan': p['customer']}, bid)
        return jsonify(id=ident)

    @app.post('/api/bookings/<int:ident>/<action>')
    def booking_action(ident, action):
        roles('owner', 'kasir')
        b = booking(ident)
        p = request.json
        if action == 'start':
            require(b['status'] == 'menunggu', 'Treatment sudah dimulai atau tidak dapat dimulai.', 409)
            start = now()
            require(start.date().isoformat() == b['planned'][:10], 'Treatment hanya dapat dimulai pada tanggal yang dijadwalkan.')
            require(start >= dt(b['planned']), 'Belum waktunya treatment. Jadwal tidak dimajukan otomatis.')
            if b['kind'] == 'reservasi':
                require(start <= dt(b['planned']) + timedelta(minutes=15), 'Toleransi 15 menit terlewati. Tinjau dengan owner; jangan mulai otomatis.', 409)
            end = start + timedelta(minutes=b['duration'])
            require(start.hour >= 11 and end.hour < 20, 'Treatment harus selesai sebelum pukul 20.00.')
            candidate = {**b, 'planned': start.isoformat(), 'block_end': end.isoformat(), 'room_end': (end + timedelta(minutes=5)).isoformat()}
            check_room(candidate, ident, True)
            selected = None
            for u in queue(b['branch_id'], start.date().isoformat()):
                if b['therapist_id'] and b['therapist_id'] != u['id']:
                    continue
                if not u['arrived'] or not u['available'] or u['busy'] or not qualified(u, candidate):
                    continue
                candidate['therapist_id'] = u['id']
                if capacity(candidate, ident):
                    selected = u['id']
                    break
            require(selected, 'Belum ada terapis hadir yang tersedia dan sesuai. Periksa kehadiran atau jadwal.', 409)
            execute("UPDATE bookings SET status='berlangsung',therapist_id=?,actual_start=?,block_end=?,room_end=? WHERE id=?", (selected, start.isoformat(), candidate['block_end'], candidate['room_end'], ident))
            execute("UPDATE rooms SET status='digunakan' WHERE id=?", (b['room_id'],))
            execute('UPDATE attendance SET last_turn=? WHERE user_id=? AND day=?', (stamp(), selected, start.date().isoformat()))
        elif action == 'finish':
            if b['status'] == 'selesai':
                return jsonify(ok=True)
            require(b['status'] == 'berlangsung', 'Treatment belum berlangsung.', 409)
            end = now()
            elapsed = (end - datetime.fromisoformat(b['actual_start'])).total_seconds() / 60
            require(elapsed >= b['duration'] or (g.user['role'] == 'owner' and p.get('reason')), 'Durasi belum terpenuhi. Owner dapat mencatat pengecualian dengan alasan.', 409)
            execute("UPDATE bookings SET status='selesai',actual_end=? WHERE id=?", (end.isoformat(), ident))
            execute("UPDATE rooms SET status='menunggu dibersihkan',cleaned_at=? WHERE id=?", ((end + timedelta(minutes=5)).isoformat(), b['room_id']))
        elif action == 'cancel':
            require(b['status'] == 'menunggu', 'Hanya treatment belum dimulai yang dapat dibatalkan.', 409)
            reason = text(p.get('reason'))
            execute("UPDATE bookings SET status='dibatalkan',cancellation_reason=? WHERE id=?", (reason, ident))
        elif action == 'pay':
            existing = one('SELECT * FROM payments WHERE booking_id=?', (ident,))
            if existing:
                return jsonify(ok=True, already_paid=True)
            require(b['status'] != 'dibatalkan', 'Transaksi dibatalkan tidak dapat dibayar.')
            require(not one("SELECT id FROM discounts WHERE booking_id=? AND state='menunggu'", (ident,)), 'Selesaikan persetujuan diskon sebelum membayar.')
            method = p.get('method')
            require(method in ('tunai', 'qris', 'transfer', 'kartu'), 'Pilih tepat satu metode pembayaran.')
            total = b['price'] - b['discount']
            tendered = integer(p.get('tendered'), total) if method == 'tunai' else total
            reference = str(p.get('reference', ''))[:160]
            require(method == 'tunai' or (p.get('verified') is True and reference.strip()), 'Konfirmasikan pemeriksaan bukti dan isi referensi pembayaran non-tunai.')
            cash = one('SELECT * FROM cash WHERE branch_id=? AND closed_at IS NULL', (b['branch_id'],))
            require(cash and cash['day'] == now().date().isoformat(), 'Buka sesi kas hari ini terlebih dahulu.')
            execute('INSERT INTO payments(booking_id,method,amount,tendered,reference,cash_id,created_by,created_at) VALUES(?,?,?,?,?,?,?,?)', (ident, method, total, tendered, reference, cash['id'] if method == 'tunai' else None, g.user['id'], stamp()))
        elif action == 'discount':
            require(b['status'] != 'dibatalkan' and not one('SELECT id FROM payments WHERE booking_id=?', (ident,)), 'Diskon hanya dapat diajukan sebelum pembayaran.')
            amount = integer(p.get('amount'), 1, b['price'])
            execute('INSERT INTO discounts(booking_id,amount,reason,requested_by,created_at) VALUES(?,?,?,?,?)', (ident, amount, text(p.get('reason')), g.user['id'], stamp()))
        else:
            abort(404)
        audit('Treatment: ' + action, {'id': ident, **p}, b['branch_id'])
        return jsonify(ok=True)

    @app.post('/api/discounts/<int:ident>')
    def decide(ident):
        roles('owner')
        d = one('SELECT * FROM discounts WHERE id=?', (ident,))
        require(d and d['state'] == 'menunggu', 'Permintaan sudah diputuskan.', 409)
        b = booking(d['booking_id'])
        require(not one('SELECT id FROM payments WHERE booking_id=?', (b['id'],)) and b['status'] != 'dibatalkan', 'Transaksi sudah dibayar atau dibatalkan.', 409)
        state = request.json.get('state')
        require(state in ('disetujui', 'ditolak'), 'Keputusan tidak valid.')
        execute('UPDATE discounts SET state=?,decided_by=?,decided_at=? WHERE id=?', (state, g.user['id'], stamp(), ident))
        if state == 'disetujui':
            execute('UPDATE bookings SET discount=? WHERE id=?', (d['amount'], b['id']))
        audit('Diskon ' + state, {'id': ident}, b['branch_id'])
        return jsonify(ok=True)

    @app.post('/api/rooms/<int:ident>/ready')
    def ready(ident):
        roles('owner', 'kasir')
        room = one('SELECT * FROM rooms WHERE id=?', (ident,))
        require(room, 'Bilik tidak ditemukan.', 404)
        branch_access(room['branch_id'])
        require(room['status'] == 'menunggu dibersihkan', 'Bilik tidak sedang menunggu pembersihan.', 409)
        require(not room['cleaned_at'] or stamp() >= room['cleaned_at'], 'Alokasi pembersihan lima menit belum selesai.')
        execute("UPDATE rooms SET status='tersedia',cleaned_at=NULL WHERE id=?", (ident,))
        audit('Bilik siap', {'bilik': room['name']}, room['branch_id'])
        return jsonify(ok=True)

    @app.post('/api/cash')
    def cash_action():
        roles('owner', 'kasir')
        p = request.json
        bid = branch_access(p.get('branch_id'))
        action = p.get('action')
        c = one('SELECT * FROM cash WHERE branch_id=? AND closed_at IS NULL', (bid,))
        if action == 'open':
            require(not c, 'Sesi kas masih terbuka.', 409)
            closer = one("SELECT id FROM users WHERE id=? AND active=1 AND (role='owner' OR (role='kasir' AND branch_id=?))", (p.get('closer_id'), bid))
            require(closer, 'Pilih kasir penutup yang bertugas terakhir.')
            execute('INSERT INTO cash(branch_id,day,opening,opened_by,closer_id) VALUES(?,?,?,?,?)', (bid, now().date().isoformat(), integer(p.get('opening')), g.user['id'], closer['id']))
        elif action == 'close':
            require(c, 'Tidak ada sesi kas terbuka.')
            require(g.user['role'] == 'owner' or g.user['id'] == c['closer_id'], 'Hanya kasir penutup yang ditunjuk atau owner dapat menutup kas.', 403)
            require(not one("SELECT b.id FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE b.branch_id=? AND substr(b.planned,1,10)<=? AND b.status!='dibatalkan' AND (p.id IS NULL OR b.status='berlangsung')", (bid, c['day'])), 'Selesaikan treatment aktif dan pembayaran tertunda sebelum tutup kas.', 409)
            expected = c['opening'] + one('SELECT coalesce(sum(amount),0) n FROM payments WHERE cash_id=?', (c['id'],))['n'] + one('SELECT coalesce(sum(amount),0) n FROM movements WHERE cash_id=?', (c['id'],))['n']
            actual = integer(p.get('actual'))
            reason = text(p.get('reason')) if actual != expected else str(p.get('reason', ''))[:160]
            execute('UPDATE cash SET closed_at=?,actual=?,expected=?,reason=?,closer_id=? WHERE id=?', (stamp(), actual, expected, reason, g.user['id'], c['id']))
        elif action == 'movement':
            roles('owner')
            require(c, 'Buka sesi kas terlebih dahulu.')
            amount = integer(p.get('amount'), -1_000_000_000)
            require(amount != 0, 'Nominal tidak boleh nol.')
            execute('INSERT INTO movements(cash_id,amount,reason,created_by,created_at) VALUES(?,?,?,?,?)', (c['id'], amount, text(p.get('reason')), g.user['id'], stamp()))
        else:
            abort(400, description='Aksi kas tidak valid.')
        audit('Kas: ' + action, p, bid)
        return jsonify(ok=True)

    @app.get('/api/export')
    def export():
        roles('owner')
        bid = branch_access(int(request.args.get('branch', 1)))
        result = rows('SELECT b.id,b.customer,b.service_name,b.duration,b.planned,b.status,b.price,b.discount,p.method,p.amount,p.created_at AS paid_at FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE b.branch_id=? ORDER BY b.id', (bid,))
        out = io.StringIO()
        fields = ['id','customer','service_name','duration','planned','status','price','discount','method','amount','paid_at']
        writer = csv.DictWriter(out, fieldnames=fields)
        writer.writeheader()
        for r in result:
            writer.writerow({k: ("'" + v if isinstance(v, str) and v.startswith(('=', '+', '-', '@', '\t', '\r')) else v) for k,v in r.items()})
        return send_file(io.BytesIO(('\ufeff' + out.getvalue()).encode('utf-8')), mimetype='text/csv', as_attachment=True, download_name='kamalaya-transaksi.csv')

    @app.get('/api/backup')
    def backup():
        roles('owner')
        destination = ROOT / 'data' / ('backup-' + secrets.token_hex(8) + '.sqlite3')
        try:
            with closing(sqlite3.connect(destination)) as target:
                db().backup(target)
            content = destination.read_bytes()
        finally:
            destination.unlink(missing_ok=True)
        return send_file(io.BytesIO(content), mimetype='application/octet-stream', as_attachment=True, download_name='kamalaya-backup.sqlite3')

    from ai import register_ai
    register_ai(app, db, rows, one, execute, roles, audit, require, text, stamp, state)
    from studio import register_studio
    register_studio(app, db, rows, one, execute, roles, audit, require, text, stamp)
    from integrations import register_integrations
    register_integrations(app, one, execute, roles, audit, require, stamp)
    return app


if __name__ == '__main__':
    from waitress import serve
    print('Kamalaya Operations: http://127.0.0.1:4180', flush=True)
    serve(create_app(), host='127.0.0.1', port=int(os.environ.get('PORT', '4180')))
