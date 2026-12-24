<?php
namespace App;

use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\HttpException;

class Operations
{
    public ?array $user = null;
    public const NAMES = ['Refleksi', 'Pijat tradisional', 'Pijat aromaterapi', 'Pijat shiatsu'];
    private const CLOCK_FIELDS = ['customer_arrived_at'=>'arrival_time','wash_at'=>'wash_time','actual_start'=>'start_time','actual_end'=>'finish_time'];

    public function __construct(public Database $db, public Access $access) {}

    public function can(string $feature, int $level = 1): bool
    {
        return $this->user && ($this->access->permissions($this->user['role'])[$feature] ?? 0) >= $level;
    }

    public function allow(string $feature, int $level = 2): void
    {
        Database::check($this->can($feature, $level), 'Anda tidak memiliki akses untuk tindakan ini.', 403);
    }

    private function any(string ...$features): bool
    {
        foreach ($features as $feature) if ($this->can($feature)) return true;
        return false;
    }

    public function roles(string ...$roles): void
    {
        Database::check($this->user && in_array($this->user['role'], $roles, true), 'Anda tidak memiliki akses untuk tindakan ini.', 403);
    }

    public function branch(mixed $id): int
    {
        Database::integer($id, 1);
        Database::check((bool) $this->db->one('SELECT id FROM branches WHERE id=? AND deleted_at IS NULL', [$id]), 'Cabang tidak ditemukan atau sudah dihapus.', 404);
        Database::check($this->user['role'] === 'owner' || $this->user['branch_id'] === $id, 'Cabang di luar akses Anda.', 403);
        return $id;
    }

    public function defaultBranch(): int
    {
        if ($this->user['role'] !== 'owner') return $this->user['branch_id'];
        $branch=$this->db->one('SELECT id FROM branches WHERE deleted_at IS NULL ORDER BY id LIMIT 1');
        Database::check((bool)$branch,'Tidak ada cabang aktif.',404);
        return $branch['id'];
    }

    public function audit(string $action, array $details, ?int $branch = null): void
    {
        $this->db->run('INSERT INTO audit(branch_id,user_id,action,details,created_at) VALUES(?,?,?,?,?)', [$branch, $this->user['id'] ?? null, $action, json_encode($details, JSON_UNESCAPED_UNICODE), Database::stamp()]);
    }

    public static function passwordMatches(string $hash, string $password): bool
    {
        if (str_starts_with($hash, 'pbkdf2:sha256:')) {
            $parts = explode('$', $hash);
            $rounds = (int) substr($parts[0], strlen('pbkdf2:sha256:'));
            return count($parts) === 3 && $rounds > 0 && $rounds <= 2000000 && hash_equals($parts[2], hash_pbkdf2('sha256', $password, $parts[1], $rounds));
        }
        return password_verify($password, $hash);
    }

    private function credentials(array $p): array
    {
        $email = strtolower(Database::text($p['email'] ?? null));
        Database::check((bool) filter_var($email, FILTER_VALIDATE_EMAIL), 'Email tidak valid.');
        $password = $p['password'] ?? '';
        Database::check(is_string($password) && strlen($password) >= 10 && strlen($password) <= 128, 'Password minimal 10 karakter, maksimal 128.');
        // SHA-256 prehash avoids bcrypt silently truncating passwords after 72 bytes.
        return [$email, 'sha256$'.password_hash(hash('sha256', $password), PASSWORD_BCRYPT)];
    }

    public function dispatch(Request $request, string $path, array $p): array|Response
    {
        $session = $request->getSession();
        if ($request->isMethod('GET')) {
            if (preg_match('#^gift-vouchers/(\d+)/download$#',$path,$match)) {
                $this->allow('vouchers',1);
                $voucher = $this->db->one('SELECT * FROM gift_vouchers WHERE id=?',[(int)$match[1]]);
                Database::check((bool)$voucher,'Gift Voucher tidak ditemukan.',404);
                $this->branch($voucher['branch_id']);
                $branch = $this->db->one('SELECT name FROM branches WHERE id=?',[$voucher['branch_id']]);
                return new Response(GiftVoucher::svg($voucher,$branch['name']),200,[
                    'Content-Type'=>'image/svg+xml; charset=utf-8',
                    'Content-Disposition'=>'attachment; filename="Kamalaya-Gift-Voucher-'.preg_replace('/[^A-Z0-9-]/i','',$voucher['code']).'.svg"',
                    'Content-Security-Policy'=>"default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox",
                ]);
            }
            return match ($path) {
                'bootstrap' => (function () use ($session) {
                    if (!$session->has('csrf')) { $session->set('csrf', bin2hex(random_bytes(32))); }
                    return ['setup_required' => !$this->db->one('SELECT id FROM users LIMIT 1'), 'csrf' => $session->get('csrf'), 'user' => $this->user, 'permissions' => $this->user ? $this->access->permissions($this->user['role']) : [], 'active_branch_id'=>$this->user ? $this->defaultBranch() : null, 'today' => Database::now()->format('Y-m-d'), 'clock' => Database::stamp()];
                })(),
                'state' => $this->state($request),
                'export' => $this->export($request),
                'backup' => $this->backup(),
                'access' => (function () { $this->allow('access', 1); return $this->access->matrix(); })(),
                default => throw new HttpException(404, 'Halaman tidak ditemukan.'),
            };
        }
        switch ($path) {
            case 'setup':
                Database::check(!$this->db->one('SELECT id FROM users LIMIT 1'), 'Setup sudah selesai.', 409);
                [$email, $hash] = $this->credentials($p);
                $branches = $p['branches'] ?? [];
                Database::check(is_array($branches) && count($branches) === 2, 'Isi nama dua cabang.');
                $names = array_map(fn($name) => Database::text($name), $branches);
                Database::check($names[0] !== $names[1], 'Nama cabang harus berbeda.');
                foreach ($names as $name) {
                    $this->db->run('INSERT INTO branches(name) VALUES(?)', [$name]);
                }
                $uid = $this->db->run('INSERT INTO users(name,email,password,role) VALUES(?,?,?,?)', [Database::text($p['name'] ?? null), $email, $hash, 'owner']);
                foreach (self::NAMES as $name) {
                    foreach ([30,60,90,120] as $duration) { $this->db->run('INSERT INTO services(name,duration) VALUES(?,?)', [$name, $duration]); }
                }
                $session->migrate(true);
                $session->replace(['uid' => $uid, 'version' => 1, 'csrf' => bin2hex(random_bytes(32))]);
                $this->user = ['id' => $uid];
                $this->audit('Setup awal', ['cabang' => $names]);
                break;
            case 'login':
                $email = substr(strtolower(trim((string) ($p['email'] ?? ''))), 0, 160);
                $key = $request->getClientIp().':'.$email;
                $attempt = $this->db->one('SELECT * FROM login_attempts WHERE "key"=?', [$key]);
                Database::check(!$attempt || $attempt['count'] < 8 || time() - $attempt['since'] > 300, 'Terlalu banyak percobaan. Coba lagi dalam lima menit.', 429);
                $u = $this->db->one('SELECT * FROM users WHERE email=?', [$email]);
                $password = (string) ($p['password'] ?? '');
                $hash = $u['password'] ?? '';
                $valid = str_starts_with($hash, 'sha256$') ? password_verify(hash('sha256', $password), substr($hash, 7)) : self::passwordMatches($hash, $password);
                if (!$u || !$u['active'] || !$valid || strlen($password) > 128) {
                    $count = $attempt && time() - $attempt['since'] <= 300 ? $attempt['count'] + 1 : 1;
                    $this->db->run('INSERT INTO login_attempts("key",count,since) VALUES(?,?,?) ON CONFLICT("key") DO UPDATE SET count=excluded.count,since=excluded.since', [$key, $count, $count > 1 ? $attempt['since'] : time()]);
                    $this->db->finish(true);
                    throw new HttpException(401, 'Email atau password salah.');
                }
                $this->db->run('DELETE FROM login_attempts WHERE "key"=?', [$key]);
                $session->migrate(true);
                $session->replace(['uid' => $u['id'], 'version' => $u['version'], 'csrf' => bin2hex(random_bytes(32))]);
                break;
            case 'logout': $session->invalidate(); break;
            case 'master': $this->master($p, $request); break;
            case 'attendance': $this->attendance($p); break;
            case 'queue-order': return $this->reorderQueue($p);
            case 'therapist-services': return $this->assignServices($p);
            case 'bookings': return ['id' => $this->newBooking($p)];
            case 'gift-vouchers': return ['voucher' => $this->sellVoucher($p)];
            case 'cash': $this->cash($p); break;
            case 'access': return $this->access->save($p, $this);
            default:
                if (preg_match('#^(?:bookings/\d+/discount|discounts/\d+)$#',$path)) throw new HttpException(410,'Persetujuan diskon sudah dihapus. Masukkan diskon langsung saat mencatat pembayaran.');
                if (preg_match('#^bookings/(\d+)/times$#',$path,$m)) return $this->saveBookingTimes((int)$m[1],$p);
                if (preg_match('#^bookings/(\d+)/therapist$#',$path,$m)) return $this->saveBookingTherapist((int)$m[1],$p);
                if (preg_match('#^bookings/(\d+)/(arrive|wash|start|finish|cancel|pay)$#', $path, $m)) { $this->bookingAction((int) $m[1], $m[2], $p); }
                elseif (str_starts_with($path, 'rooms/')) { throw new HttpException(410, 'Fitur alokasi bilik telah dihapus.'); }
                else { throw new HttpException(404, 'Tindakan tidak ditemukan.'); }
        }
        return ['ok' => true];
    }

    public function state(Request $request): array
    {
        $requested = (int)$request->query->get('branch',$this->defaultBranch());
        $available = $this->db->one('SELECT id FROM branches WHERE id=? AND deleted_at IS NULL',[$requested]);
        $bid = $this->branch($this->user['role']==='owner' && !$available ? $this->defaultBranch() : $requested);
        $day = $request->query->get('day', Database::now()->format('Y-m-d'));
        self::date($day.'T00:00');
        $owner = $this->user['role'] === 'owner';
        $data = ['branches' => BranchService::listing($this->db,$owner ? null : $bid), 'day' => $day, 'user' => $this->user, 'permissions' => $this->access->permissions($this->user['role']), 'clock' => Database::stamp()];
        $data['branch_id']=$bid;
        foreach (['people','queue','services','addons','attendance','exceptions','bookings','payments','vouchers','cash','audit','movements'] as $key) $data[$key] = [];
        $actorAccess = $data['permissions'];
        $data['assignable_roles'] = array_values(array_filter(array_keys(Access::ROLES), function ($role) use ($owner, $actorAccess) {
            if ($owner) return true;
            if ($role === 'owner') return false;
            foreach ($this->access->permissions($role) as $feature => $level) if ($level > $actorAccess[$feature]) return false;
            return true;
        }));
        $schedule = $this->any('dashboard','operations','reservations','pos','reports');
        $team = $this->any('dashboard','operations','reservations','team','attendance','therapist_services','queue_order');
        if ($team || $this->any('users','cash')) {
            $data['people'] = $this->db->rows("SELECT id,name,CASE WHEN password='!no-login' THEN NULL ELSE email END AS email,CASE WHEN password='!no-login' THEN 0 ELSE 1 END AS login_enabled,role,branch_id,active,off_day,shift_start,shift_end FROM users WHERE branch_id=? OR role='owner'", [$bid]);
        }
        if ($team || $this->can('users')) {
            $data['queue'] = $this->queue($bid,$day);
            $data['attendance'] = $this->db->rows("SELECT a.* FROM attendance a JOIN users u ON u.id=a.user_id WHERE u.branch_id=? AND u.role='terapis' AND a.day=?", [$bid,$day]);
        }
        if ($team || $this->can('users')) {
            $data['exceptions'] = $this->db->rows('SELECT e.* FROM exceptions e JOIN users u ON u.id=e.user_id WHERE u.branch_id=?', [$bid]);
        }
        if ($schedule || $team || $this->any('catalog','users')) {
            $offers=CatalogService::items($this->db,$bid,'service');
            $data['services']=array_values(array_filter($offers,fn($s)=>$s['duration']>0));
            $data['addons']=array_values(array_filter($offers,fn($s)=>$s['duration']===0));
        }
        $data['queue_revision'] = $this->db->one('SELECT revision FROM therapist_queue WHERE branch_id=? AND day=?',[$bid,$day])['revision'] ?? 0;
        $data['queue_manual'] = (bool)$this->db->one('SELECT user_id FROM therapist_queue_order WHERE branch_id=? AND day=? LIMIT 1',[$bid,$day]);
        if ($schedule) {
            $data['bookings'] = $this->db->rows("SELECT b.*,p.method,p.amount AS paid,p.created_at AS paid_at,p.reference,p.tendered,u.name AS therapist FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id LEFT JOIN users u ON u.id=b.therapist_id WHERE b.branch_id=? AND (substr(b.planned,1,10)=? OR (b.status!='dibatalkan' AND p.id IS NULL)) ORDER BY b.planned", [$bid,$day]);
            foreach ($data['bookings'] as &$booking) { $booking=AddOnService::present($booking);unset($booking['room_id'],$booking['room_end']); } unset($booking);
        }
        if ($this->any('dashboard','pos','cash','reports')) {
            $data['payments'] = $this->db->rows("SELECT p.*,b.customer,b.status,b.service_name,b.duration,'treatment' AS type,NULL AS voucher_code FROM payments p JOIN bookings b ON b.id=p.booking_id WHERE b.branch_id=? AND substr(p.created_at,1,10)=?
                UNION ALL SELECT v.id,NULL,v.method,v.amount,v.tendered,v.reference,v.cash_id,v.created_by,v.created_at,v.customer,'terjual','Gift Voucher',0,'gift-voucher',v.code FROM gift_vouchers v WHERE v.branch_id=? AND substr(v.created_at,1,10)=? ORDER BY created_at,id", [$bid,$day,$bid,$day]);
        }
        if ($this->can('vouchers')) $data['vouchers'] = array_map([GiftVoucher::class,'present'],$this->db->rows('SELECT v.*,u.name AS cashier FROM gift_vouchers v JOIN users u ON u.id=v.created_by WHERE v.branch_id=? AND substr(v.created_at,1,10)=? ORDER BY v.id DESC', [$bid,$day]));
        if ($this->any('cash','pos','vouchers','dashboard')) {
            $data['cash'] = $this->db->rows('SELECT c.*,u.name AS closer FROM cash c LEFT JOIN users u ON u.id=c.closer_id WHERE c.branch_id=? ORDER BY c.id DESC LIMIT 30', [$bid]);
            foreach ($data['cash'] as &$c) {
                $c['calculated'] = $this->cashTotal($c);
                if (!$c['closed_at'] && $this->can('cash')) $c['pending'] = $this->cashPending($bid);
            }
            unset($c);
        }
        if ($this->can('audit')) $data['audit'] = $this->db->rows("SELECT a.*,u.name AS actor FROM audit a LEFT JOIN users u ON u.id=a.user_id WHERE (a.branch_id=? OR (a.branch_id IS NULL AND ?='owner')) AND (a.action NOT LIKE 'HRD:%' OR ?=1) ORDER BY a.id DESC LIMIT 100", [$bid,$this->user['role'],(int) $this->can('hrd')]);
        if ($this->any('cash','cash_movements')) $data['movements'] = $this->db->rows('SELECT m.* FROM movements m JOIN cash c ON c.id=m.cash_id WHERE c.branch_id=? ORDER BY m.id DESC', [$bid]);
        return $data;
    }

    public static function date(mixed $value): \DateTimeImmutable
    {
        Database::check(is_string($value) && (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/D', $value), 'Tanggal atau jam tidak valid.');
        $result = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', strlen($value) === 16 ? $value.':00' : $value, new \DateTimeZone('Asia/Jakarta'));
        $errors = \DateTimeImmutable::getLastErrors();
        Database::check($result !== false && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])), 'Tanggal atau jam tidak valid.');
        return $result;
    }

    private function working(array $u, string $day): bool
    {
        $ex = $this->db->one('SELECT kind FROM exceptions WHERE user_id=? AND day=?', [$u['id'],$day]);
        return $ex ? $ex['kind'] === 'masuk' : (int) self::date($day.'T00:00')->format('N') - 1 !== $u['off_day'];
    }

    private function qualified(array $u, array $b): bool
    {
        return $u['active'] && $u['branch_id'] === $b['branch_id'] && $this->working($u, substr($b['planned'],0,10)) && $u['shift_start'] <= substr($b['planned'],11,5) && substr($b['block_end'],11,5) <= $u['shift_end'] && (bool) $this->db->one('SELECT 1 FROM therapist_services WHERE user_id=? AND service_id=?', [$u['id'],$b['service_id']]);
    }

    private function overlaps(array $a, array $b): bool
    {
        return $a['planned'] < $b['block_end'] && $a['block_end'] > $b['planned'];
    }

    private function capacity(array $candidate, int $exclude = 0): bool
    {
        $jobs = $this->db->rows("SELECT * FROM bookings WHERE branch_id=? AND substr(planned,1,10)=? AND status IN ('menunggu','berlangsung') AND id!=?", [$candidate['branch_id'],substr($candidate['planned'],0,10),$exclude]);
        $jobs[] = $candidate;
        $people = $this->db->rows("SELECT * FROM users WHERE role='terapis' AND active=1 AND branch_id=?", [$candidate['branch_id']]);
        $options = [];
        foreach ($jobs as $job) {
            $opts = array_values(array_filter($people, fn($u) => (!$job['therapist_id'] || $u['id'] === $job['therapist_id']) && $this->qualified($u,$job)));
            if (!$opts) { return false; }
            $options[] = [$job,$opts];
        }
        usort($options, fn($a,$b) => [count($a[1]),$a[0]['planned']] <=> [count($b[1]),$b[0]['planned']]);
        $assigned = []; $attempts = 0;
        $solve = function ($i) use (&$solve,&$assigned,&$attempts,$options) {
            Database::check(++$attempts <= 50000, 'Jadwal terlalu kompleks. Pilih terapis tertentu.', 409);
            if ($i === count($options)) { return true; }
            [$job,$opts] = $options[$i];
            foreach ($opts as $u) {
                $uid = $u['id'];
                $conflicts = array_filter($assigned[$uid] ?? [], fn($other) => $this->overlaps($job,$other));
                if (!$conflicts) {
                    $assigned[$uid][] = $job;
                    if ($solve($i+1)) { return true; }
                    array_pop($assigned[$uid]);
                }
            }
            return false;
        };
        return $solve(0);
    }

    private function queue(int $bid, string $day): array
    {
        $users = $this->db->rows("SELECT u.*,a.arrived,a.available,a.last_turn FROM users u LEFT JOIN attendance a ON a.user_id=u.id AND a.day=? WHERE u.branch_id=? AND u.role='terapis' AND u.active=1", [$day,$bid]);
        foreach ($users as &$u) {
            $prev = $this->db->one('SELECT max(day) AS day FROM attendance WHERE user_id=? AND day<?', [$u['id'],$day])['day'];
            $u['previous_count'] = $prev ? $this->db->one("SELECT count(*) n FROM bookings WHERE therapist_id=? AND status='selesai' AND substr(actual_end,1,10)=?", [$u['id'],$prev])['n'] : 0;
            $u['previous_day'] = $prev;
            $u['assigned_services'] = $this->db->rows('SELECT s.id,s.name,s.duration,s.active,s.deleted_at FROM therapist_services t JOIN services s ON s.id=t.service_id WHERE t.user_id=? ORDER BY s.name,s.duration',[$u['id']]);
            $u['service_ids'] = array_column($u['assigned_services'],'id');
            $u['skills'] = array_values(array_unique(array_column(array_filter($u['assigned_services'],fn($v) => !$v['deleted_at'] && $v['active']),'name')));
            $u['working'] = $this->working($u,$day);
            $u['busy'] = (bool) $this->db->one("SELECT id FROM bookings WHERE therapist_id=? AND status='berlangsung'", [$u['id']]);
            $u['login_enabled'] = $u['password'] === '!no-login' ? 0 : 1;
            if (!$u['login_enabled']) $u['email'] = null;
            unset($u['password']);
        }
        unset($u);
        usort($users, fn($a,$b) => [!$a['arrived'],$a['last_turn'] ?? '',$a['previous_count'],$a['arrived'] ?? '',$a['id']] <=> [!$b['arrived'],$b['last_turn'] ?? '',$b['previous_count'],$b['arrived'] ?? '',$b['id']]);
        $positions = array_column($this->db->rows('SELECT user_id,position FROM therapist_queue_order WHERE branch_id=? AND day=?',[$bid,$day]),'position','user_id');
        if ($positions) {
            $fallback = array_flip(array_column($users,'id'));
            usort($users,fn($a,$b) => [$positions[$a['id']] ?? PHP_INT_MAX,$fallback[$a['id']]] <=> [$positions[$b['id']] ?? PHP_INT_MAX,$fallback[$b['id']]]);
        }
        return $users;
    }

    private function storeQueue(int $bid, string $day, array $ids): void
    {
        $this->db->run('DELETE FROM therapist_queue_order WHERE branch_id=? AND day=?',[$bid,$day]);
        foreach ($ids as $position => $id) $this->db->run('INSERT INTO therapist_queue_order VALUES(?,?,?,?)',[$bid,$day,$id,$position]);
        $this->db->run('INSERT INTO therapist_queue(branch_id,day,revision) VALUES(?,?,1) ON CONFLICT(branch_id,day) DO UPDATE SET revision=therapist_queue.revision+1',[$bid,$day]);
    }

    private function reorderQueue(array $p): array
    {
        $this->allow('queue_order');
        $bid = $this->branch($p['branch_id'] ?? null);
        $day = self::date(($p['day'] ?? '').'T00:00')->format('Y-m-d');
        Database::check($day >= Database::now()->format('Y-m-d'),'Urutan pada tanggal lampau tidak dapat diubah.');
        $revision = $this->db->one('SELECT revision FROM therapist_queue WHERE branch_id=? AND day=?',[$bid,$day])['revision'] ?? 0;
        Database::check(($p['revision'] ?? null) === $revision,'Giliran sudah berubah. Muat ulang sebelum mengatur urutan.',409);
        $ids = $p['order'] ?? null;
        Database::check(is_array($ids) && array_is_list($ids) && count($ids) <= 1000,'Daftar urutan tidak valid.');
        foreach ($ids as $id) Database::integer($id,1);
        $before = array_column($this->queue($bid,$day),'id');
        $sorted = $ids; sort($sorted); $expected = $before; sort($expected);
        Database::check($sorted === $expected,'Daftar terapis berubah atau mengandung duplikat. Muat ulang daftar.',409);
        $this->storeQueue($bid,$day,$ids);
        $this->audit('Giliran terapis diatur',['tanggal'=>$day,'sebelum'=>$before,'sesudah'=>$ids],$bid);
        return ['ok'=>true,'revision'=>$revision+1];
    }

    private function serviceIds(array $p, ?int $user = null): array
    {
        if (array_key_exists('service_ids',$p)) {
            $ids = $p['service_ids'];
            Database::check(is_array($ids) && array_is_list($ids) && count($ids) <= 1000,'Daftar jasa tidak valid.');
            foreach ($ids as $id) {
                Database::integer($id,1);
                Database::check((bool)$this->db->one('SELECT s.id FROM services s WHERE s.id=? AND s.duration>0 AND (s.deleted_at IS NULL OR EXISTS(SELECT 1 FROM therapist_services t WHERE t.service_id=s.id AND t.user_id=?))',[$id,$user]),'Jasa treatment tidak ditemukan.',404);
            }
            Database::check(count($ids) === count(array_unique($ids)),'Jasa tidak boleh duplikat.');
            return $ids;
        }
        $names = $p['skills'] ?? [];
        Database::check(is_array($names) && array_is_list($names) && count($names) <= 1000,'Kompetensi tidak valid.');
        $ids = [];
        foreach (array_unique($names) as $name) {
            $rows = $this->db->rows('SELECT id FROM services WHERE name=? AND duration>0 AND deleted_at IS NULL',[Database::text($name,120)]);
            Database::check((bool)$rows,'Jasa tidak ditemukan.');
            array_push($ids,...array_column($rows,'id'));
        }
        return $ids;
    }

    private function replaceServices(int $id, array $ids): void
    {
        $this->db->run('DELETE FROM therapist_services WHERE user_id=?',[$id]);
        foreach ($ids as $service) $this->db->run('INSERT INTO therapist_services VALUES(?,?)',[$id,$service]);
        $this->db->run('UPDATE users SET skills_version=skills_version+1 WHERE id=?',[$id]);
    }

    private function validateCapacity(int $bid): void
    {
        $jobs = $this->db->rows("SELECT * FROM bookings WHERE branch_id=? AND status IN ('menunggu','berlangsung') AND (substr(planned,1,10)>=? OR status='berlangsung') ORDER BY planned,id",[$bid,Database::now()->format('Y-m-d')]);
        foreach ($jobs as $job) Database::check($this->capacity($job,$job['id']),'Perubahan kompetensi akan membuat reservasi aktif kehilangan terapis yang sesuai.',409);
    }

    private function assignServices(array $p): array
    {
        $this->allow('therapist_services');
        Database::check(!array_key_exists('product_id',$p) && !array_key_exists('product_ids',$p) && ($p['kind'] ?? 'service') === 'service','Hanya jasa yang dapat diassign ke terapis.');
        $bid = $this->branch($p['branch_id'] ?? null);
        $id = Database::integer($p['therapist_id'] ?? null,1);
        $u = $this->db->one("SELECT * FROM users WHERE id=? AND branch_id=? AND role='terapis' AND active=1",[$id,$bid]);
        Database::check((bool)$u,'Terapis aktif tidak ditemukan di cabang ini.',404);
        Database::check(($p['version'] ?? null) === $u['skills_version'],'Assignment jasa sudah berubah. Muat ulang daftar.',409);
        Database::check(array_key_exists('service_ids',$p),'Pilih daftar jasa.');
        $ids = $this->serviceIds($p,$id);
        $before = array_column($this->db->rows('SELECT service_id FROM therapist_services WHERE user_id=?',[$id]),'service_id');
        $this->replaceServices($id,$ids);
        $this->validateCapacity($bid);
        $this->audit('Assignment jasa terapis diubah',['terapis'=>$id,'sebelum'=>$before,'sesudah'=>$ids],$bid);
        return ['ok'=>true,'version'=>$u['skills_version']+1];
    }

    private function master(array $p, Request $request): void
    {
        $kind = $p['kind'] ?? '';
        $this->allow(match ($kind) { 'service' => 'catalog', 'branch' => 'branches', 'user' => 'users', 'exception' => 'team', default => 'access' });
        if ($kind === 'service') {
            $price = Database::integer($p['price'] ?? null,1);
            Database::check((bool) $this->db->one('SELECT id FROM services WHERE id=? AND deleted_at IS NULL', [$p['id'] ?? null]), 'Layanan tidak ditemukan.');
            $bid = $this->branch($p['branch_id'] ?? $this->defaultBranch());
            CatalogService::storePrice($this->db,$bid,'service',(int)$p['id'],$price,(int)($p['active'] ?? true));
            $p['branch_id'] = $bid;
        } elseif ($kind === 'branch') {
            $id = $this->branch($p['id'] ?? null);
            $version = $this->db->one('SELECT version FROM branches WHERE id=?',[$id])['version'];
            (new BranchService($this->db,$this))->save($id,$p+['version'=>$version]);
            return;
        } elseif ($kind === 'user') {
            Database::check(!array_key_exists('commission_basis_points',$p) && !array_key_exists('commission',$p) && !array_key_exists('commission_rate',$p), 'Komisi terapis hanya dapat diubah melalui fitur StaffComm.');
            $role = $p['role'] ?? '';
            Database::check(in_array($role,['owner','manager','kasir','terapis','ob'],true), 'Peran tidak valid.');
            $bid = $role === 'owner' ? null : $this->branch($p['branch_id'] ?? null);
            $uid = $p['id'] ?? null; $active = (int) ($p['active'] ?? true);
            $u = $uid ? $this->db->one('SELECT * FROM users WHERE id=?', [$uid]) : null;
            Database::check(!$uid || (bool) $u,'Pengguna tidak ditemukan.');
            if ($this->user['role'] !== 'owner') {
                Database::check($role !== 'owner' && (!$u || $u['role'] !== 'owner') && (!$u || $u['id'] !== $this->user['id']), 'Hanya Owner dapat mengubah akun Owner atau akun administrator sendiri.', 403);
                if ($u) $this->branch($u['branch_id']);
                $actorAccess = $this->access->permissions($this->user['role']);
                foreach ($this->access->permissions($role) as $feature => $level) {
                    Database::check($level <= $actorAccess[$feature], 'Tidak dapat menetapkan peran dengan akses lebih tinggi dari akses Anda.', 403);
                }
            }
            $start = $p['shift_start'] ?? '11:00'; $end = $p['shift_end'] ?? '20:00';
            Database::check((bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$start) && (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$end) && $start < $end, 'Jam kerja tidak valid.');
            $off = Database::integer($p['off_day'] ?? 6,0,6);
            $withoutLogin = $role === 'terapis' && empty($p['email']) && empty($p['password']);
            // Keep legacy login columns without granting a login to new therapist records.
            $email = $withoutLogin ? ($u['email'] ?? 'staff-'.bin2hex(random_bytes(16)).'@no-login.kamalaya.invalid') : strtolower(Database::text($p['email'] ?? null));
            Database::check((bool) filter_var($email,FILTER_VALIDATE_EMAIL), 'Email tidak valid.');
            Database::check($role === 'terapis' || !$u || $u['password'] !== '!no-login' || !empty($p['password']), 'Isi password untuk mengaktifkan akses login pada peran ini.');
            $serviceIds = $role === 'terapis' ? $this->serviceIds($p,$uid) : [];
            $values = [Database::text($p['name'] ?? null),$email,$role,$bid,$active,$off,$start,$end];
            if ($uid) {
                Database::check(!($u['role'] === 'owner' && $u['active'] && ($role !== 'owner' || !$active)) || $this->db->one("SELECT count(*) n FROM users WHERE role='owner' AND active=1")['n'] > 1, 'Owner aktif terakhir tidak dapat dinonaktifkan.');
                Database::check(!$this->db->one("SELECT id FROM bookings WHERE therapist_id=? AND status IN ('menunggu','berlangsung')",[$uid]), 'Selesaikan penugasan aktif sebelum mengubah profil terapis.',409);
                $this->db->run('UPDATE users SET name=?,email=?,role=?,branch_id=?,active=?,off_day=?,shift_start=?,shift_end=?,version=version+1 WHERE id=?',[...$values,$uid]);
                if (!empty($p['password'])) { [, $hash] = $this->credentials($p); $this->db->run('UPDATE users SET password=? WHERE id=?',[$hash,$uid]); }
                if ($uid === $this->user['id']) { $request->getSession()->set('version',$u['version']+1); }
            } else {
                $hash = $withoutLogin ? '!no-login' : $this->credentials($p)[1];
                $uid = $this->db->run('INSERT INTO users(name,email,role,branch_id,active,off_day,shift_start,shift_end,password) VALUES(?,?,?,?,?,?,?,?,?)',[...$values,$hash]);
            }
            $this->replaceServices($uid,$serviceIds);
            if ($bid) $this->validateCapacity($bid);
            unset($p['password']); $p['id'] = $uid;
        } elseif ($kind === 'exception') {
            $uid = Database::integer($p['user_id'] ?? null,1);
            $employee = $this->db->one('SELECT id,branch_id FROM users WHERE id=?',[$uid]);
            Database::check((bool) $employee && $employee['branch_id'] !== null,'Pegawai tidak ditemukan.');
            $this->branch($employee['branch_id']);
            $day = self::date(($p['day'] ?? '').'T00:00')->format('Y-m-d');
            Database::check(in_array($p['type'] ?? '',['izin','masuk','hapus'],true),'Jenis pengecualian tidak valid.');
            Database::check(!$this->db->one("SELECT id FROM bookings WHERE therapist_id=? AND substr(planned,1,10)=? AND status IN ('menunggu','berlangsung')",[$uid,$day]),'Ada penugasan pada tanggal tersebut.',409);
            $this->db->run('DELETE FROM exceptions WHERE user_id=? AND day=?',[$uid,$day]);
            if ($p['type'] !== 'hapus') { $this->db->run('INSERT INTO exceptions VALUES(?,?,?,?)',[$uid,$day,$p['type'],Database::text($p['reason'] ?? null)]); }
        } else { throw new HttpException(400,'Jenis pengaturan tidak valid.'); }
        $this->audit('Pengaturan '.$kind,$p,$p['branch_id'] ?? null);
    }

    private function attendance(array $p): void
    {
        $this->allow('attendance');
        $u = $this->db->one("SELECT * FROM users WHERE id=? AND role='terapis' AND active=1",[$p['user_id'] ?? null]);
        Database::check((bool) $u,'Hanya kehadiran terapis aktif yang dapat dicatat.'); $this->branch($u['branch_id']);
        $day = Database::now()->format('Y-m-d');
        Database::check($this->working($u,$day),'Pegawai libur. Owner dapat membuat pengecualian jadwal.');
        $this->db->run('INSERT INTO attendance(user_id,day,arrived,available) VALUES(?,?,?,?) ON CONFLICT(user_id,day) DO UPDATE SET available=excluded.available',[$u['id'],$day,Database::stamp(),(int) ($p['available'] ?? true)]);
        $this->audit('Kehadiran',['pegawai' => $u['name'],'tersedia' => $p['available'] ?? true],$u['branch_id']);
    }

    private function booking(int $id): array
    {
        $b = $this->db->one('SELECT * FROM bookings WHERE id=?',[$id]);
        Database::check((bool) $b,'Transaksi tidak ditemukan.',404); $this->branch($b['branch_id']); return $b;
    }



    private function newBooking(array $p): int
    {
        $this->allow('reservations'); $bid = $this->branch($p['branch_id'] ?? null);
        $key = Database::text($p['request_key'] ?? null,80);
        $existing = $this->db->one('SELECT id,branch_id,addons FROM bookings WHERE request_key=?',[$key]);
        if ($existing) {
            $this->branch($existing['branch_id']);
            Database::check(!array_key_exists('addons',$p) || AddOnService::selection($p['addons'])===AddOnService::selection(AddOnService::lines($existing)),'Reservasi sudah tersimpan dengan Add On berbeda. Muat ulang sebelum melanjutkan.',409);
            return $existing['id'];
        }
        $svc = CatalogService::offer($this->db,$bid,(int)($p['service_id'] ?? 0));
        Database::check($svc && $svc['active'] && $svc['price'] > 0,'Jasa tidak ditawarkan atau harga cabang belum diatur.');
        Database::check($svc['duration']>0,'Add On harus ditambahkan pada treatment utama, bukan dijadikan reservasi tersendiri.');
        $start = self::date($p['planned'] ?? null);
        Database::check($start->format('Y-m-d') >= Database::now()->format('Y-m-d'),'Tanggal reservasi tidak boleh sebelum hari ini.');
        $kind = $p['kind'] ?? ''; Database::check(in_array($kind,['reservasi','walk-in'],true),'Jenis kedatangan tidak valid.');
        $end = $start->modify('+'.($svc['duration']+($kind === 'reservasi' ? 15 : 0)).' minutes');
        Database::check($start->format('H') >= 11 && $end->format('Y-m-d') === $start->format('Y-m-d') && $end->format('H') < 20,'Treatment termasuk buffer harus selesai sebelum pukul 20.00.');
        $candidate = ['branch_id' => $bid,'service_id' => $svc['id'],'service_name' => $svc['name'],'planned' => $start->format('Y-m-d\TH:i:s'),'block_end' => $end->format('Y-m-d\TH:i:s'),'room_end' => $end->format('Y-m-d\TH:i:s'),'therapist_id' => ($p['therapist_id'] ?? null) ?: null,'room_id' => null];
        Database::check($this->capacity($candidate),'Kapasitas terapis yang kompeten tidak tersedia. Pilih waktu lain.',409);
        $customer = $this->saleCustomer($p, $bid);
        $name = $customer['name']; $phone = $customer['phone']; $customerId = $customer['id'];
        $id = $this->db->run('INSERT INTO bookings(request_key,branch_id,customer,phone,service_id,service_name,duration,price,therapist_id,room_id,planned,block_end,room_end,kind,created_by,created_at,customer_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$key,$bid,$name,$phone,$svc['id'],$svc['name'],$svc['duration'],$svc['price'],$candidate['therapist_id'],$candidate['room_id'],$candidate['planned'],$candidate['block_end'],$candidate['room_end'],$kind,$this->user['id'],Database::stamp(),$customerId]);
        $addons=AddOnService::quote($this->db,$bid,$p['addons'] ?? []);
        AddOnService::save($this->db,$this,$this->booking($id),$addons);
        $this->audit('Transaksi dibuat',['id' => $id,'jenis' => $kind,'pelanggan' => $p['customer']],$bid); return $id;
    }

    private function saleCustomer(array $p, int $bid): array
    {
        $name = Database::text($p['customer'] ?? null);
        $phone = CustomerService::phone($p['phone'] ?? '');
        if (!empty($p['customer_id'])) {
            $customerId = Database::integer($p['customer_id'],1);
            $customer = $this->db->one('SELECT * FROM customers WHERE id=? AND branch_id=?',[$customerId,$bid]);
            Database::check((bool) $customer,'Customer tidak ditemukan di cabang ini.',404);
            Database::check($name === $customer['name'] && CustomerService::phoneKey($phone) === $customer['phone_key'],'Pilih ulang customer atau gunakan data customer baru.',409);
        } else {
            $customerId = CustomerService::resolve($this->db,$bid,$name,$phone);
        }
        return ['id' => $customerId, 'name' => $name, 'phone' => $phone];
    }

    private function paymentDetails(array $p, int $branch, int $total): array
    {
        $method = $p['method'] ?? '';
        Database::check(in_array($method,['tunai','qris','transfer','kartu'],true),'Pilih satu metode pembayaran.');
        $tendered = $method === 'tunai' ? Database::integer($p['tendered'] ?? null,$total) : $total;
        $reference = $p['reference'] ?? '';
        Database::check(is_string($reference) && mb_strlen($reference) <= 160, 'Referensi pembayaran maksimal 160 karakter.');
        $reference = trim($reference);
        Database::check($method === 'tunai' || (($p['verified'] ?? false) === true && $reference !== ''), 'Konfirmasikan pemeriksaan bukti dan isi referensi non-tunai.');
        $cash = $this->db->one('SELECT * FROM cash WHERE branch_id=? AND closed_at IS NULL',[$branch]);
        Database::check($cash && $cash['day'] === Database::now()->format('Y-m-d'),'Buka sesi kas hari ini terlebih dahulu.');
        return ['method' => $method, 'tendered' => $tendered, 'reference' => $reference, 'cash_id' => $method === 'tunai' ? $cash['id'] : null];
    }

    private function sellVoucher(array $p): array
    {
        $this->allow('vouchers');
        $branch = $this->branch($p['branch_id'] ?? null);
        $key = Database::text($p['request_key'] ?? null,80);
        $amount = Database::integer($p['amount'] ?? null,1);
        $name = Database::text($p['customer'] ?? null);
        $phone = CustomerService::phone($p['phone'] ?? '');
        $reference = $p['reference'] ?? '';
        $expires = $p['expires_on'] ?? GiftVoucher::defaultExpiry(Database::stamp());
        Database::check(is_string($expires) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$expires),'Tanggal berlaku voucher tidak valid.');
        self::date($expires.'T00:00');
        Database::check(is_string($reference) && mb_strlen($reference) <= 160, 'Referensi pembayaran maksimal 160 karakter.');
        $existing = $this->db->one('SELECT * FROM gift_vouchers WHERE request_key=?',[$key]);
        if ($existing) {
            $this->branch($existing['branch_id']);
            Database::check($existing['branch_id'] === $branch && $existing['amount'] === $amount && $existing['customer'] === $name && CustomerService::phoneKey($existing['phone']) === CustomerService::phoneKey($phone) && $existing['method'] === ($p['method'] ?? '') && $existing['reference'] === trim($reference) && $existing['tendered'] === (($p['method'] ?? '') === 'tunai' ? ($p['tendered'] ?? null) : $amount) && (empty($p['customer_id']) || $p['customer_id'] === $existing['customer_id']), 'Permintaan ini sudah tersimpan dengan data berbeda. Muat ulang sebelum membuat penjualan baru.',409);
            $existing = GiftVoucher::present($existing);
            Database::check(!array_key_exists('expires_on',$p) || $expires === $existing['expires_on'],'Permintaan voucher sudah tersimpan dengan masa berlaku berbeda.',409);
            return $existing;
        }
        Database::check($expires >= Database::now()->format('Y-m-d'),'Masa berlaku voucher tidak boleh sebelum tanggal pembelian.');
        $payment = $this->paymentDetails($p, $branch, $amount);
        $customer = $this->saleCustomer($p, $branch);
        $code = 'KGV-'.strtoupper(bin2hex(random_bytes(6)));
        $id = $this->db->run('INSERT INTO gift_vouchers(request_key,branch_id,customer_id,customer,phone,code,amount,method,tendered,reference,cash_id,created_by,created_at,expires_on) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$key,$branch,$customer['id'],$customer['name'],$customer['phone'],$code,$amount,$payment['method'],$payment['tendered'],$payment['reference'],$payment['cash_id'],$this->user['id'],Database::stamp(),$expires]);
        $this->audit('Gift Voucher terjual',['voucher_id' => $id,'kode' => $code,'nominal' => $amount,'metode' => $payment['method'],'customer_id' => $customer['id'],'expires_on'=>$expires],$branch);
        return $this->db->one('SELECT * FROM gift_vouchers WHERE id=?',[$id]);
    }

    private function bookingMoment(array $booking, mixed $clock, ?string $existing = null): \DateTimeImmutable
    {
        Database::check(is_string($clock) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$clock),'Jam harus memakai format 24 jam HH:MM.');
        $now = Database::now();
        $day = substr($existing ?? $booking['planned'],0,10);
        $moment = $existing && substr($existing,11,5) === $clock ? self::date($existing) : self::date($day.'T'.$clock);
        if (!$existing && $day === $now->format('Y-m-d') && $clock === $now->format('H:i')) $moment = $now;
        return $moment;
    }

    private function saveBookingTimes(int $id, array $p): array
    {
        $this->allow('reservations'); $this->allow('reservation_times');
        $before = $this->booking($id);
        $original = $p['original_times'] ?? null;
        // Older open tabs can still update their three fields without overwriting Cuci.
        $legacy = is_array($original) && count($original) === 3 && !array_key_exists('wash_at',$original);
        Database::check(is_array($original) && (count($original) === 4 || $legacy),'Muat ulang detail transaksi sebelum mengubah jam.');
        Database::check((bool)array_intersect(array_keys($p),array_values(self::CLOCK_FIELDS)),'Isi setidaknya satu jam pelayanan.');
        $after = []; $beforeTimes = []; $changed = [];
        foreach (self::CLOCK_FIELDS as $column=>$input) {
            $beforeTimes[$column] = $before[$column];
            if (!($legacy && $column === 'wash_at')) Database::check(array_key_exists($column,$original) && $original[$column] === $before[$column],'Jam transaksi sudah berubah. Muat ulang detail sebelum menyimpan.',409);
            else Database::check(!array_key_exists($input,$p),'Muat ulang detail untuk mengubah jam Cuci.',409);
            $after[$column] = $before[$column];
            if (array_key_exists($input,$p)) $after[$column] = $p[$input] === null || $p[$input] === '' ? null : $this->bookingMoment($before,$p[$input],$before[$column])->format('Y-m-d\TH:i:s');
            if ($after[$column] !== $beforeTimes[$column]) $changed[] = $column;
        }
        // These are editable recorded attributes, independent of workflow and allocated slots.
        if ($changed) {
            $this->db->run('UPDATE bookings SET customer_arrived_at=?,wash_at=?,actual_start=?,actual_end=? WHERE id=?',[$after['customer_arrived_at'],$after['wash_at'],$after['actual_start'],$after['actual_end'],$id]);
            $this->audit('Jam reservasi diubah',['booking_id'=>$id,'sebelum'=>$beforeTimes,'sesudah'=>$after,'changed_fields'=>$changed],$before['branch_id']);
        }
        if (array_key_exists('therapist_id',$p)) return $this->saveBookingTherapist($id,$p);
        return ['booking'=>$this->booking($id)];
    }

    private function saveBookingTherapist(int $id, array $p): array
    {
        $this->allow('reservations');
        $before = $this->booking($id);
        Database::check(array_key_exists('original_therapist_id',$p) && array_key_exists('therapist_id',$p),'Muat ulang detail transaksi sebelum mengubah terapis.');
        Database::check($p['original_therapist_id'] === $before['therapist_id'] && ($p['original_status'] ?? null) === $before['status'],'Alokasi atau status reservasi sudah berubah. Muat ulang sebelum menyimpan.',409);
        $next = $p['therapist_id'] === null ? null : Database::integer($p['therapist_id'],1);
        if ($next === $before['therapist_id']) return ['booking'=>$before];
        $active = in_array($before['status'],['menunggu','berlangsung'],true);
        $candidate = array_replace($before,['therapist_id'=>$next]);
        $therapist = null;
        if ($next !== null) {
            $therapist = $this->db->one("SELECT * FROM users WHERE id=? AND branch_id=? AND role='terapis' AND active=1",[$next,$before['branch_id']]);
            Database::check((bool)$therapist,'Pilih terapis aktif dari cabang reservasi ini.');
            Database::check((bool)$this->db->one('SELECT user_id FROM therapist_services WHERE user_id=? AND service_id=?',[$next,$before['service_id']]),'Terapis belum memiliki kompetensi untuk jasa ini.',409);
            if ($active) Database::check($this->qualified($therapist,$candidate),'Jadwal kerja terapis tidak sesuai alokasi reservasi.',409);
        } else Database::check(in_array($before['status'],['menunggu','dibatalkan'],true),'Reservasi berlangsung atau selesai harus memiliki terapis.');
        if ($active) Database::check($this->capacity($candidate,$id),'Terapis bentrok atau kapasitas kompeten tidak tersedia pada alokasi tersebut.',409);
        $day = substr($before['planned'],0,10);
        if ($before['status'] === 'berlangsung') {
            $attendance = $this->db->one('SELECT available FROM attendance WHERE user_id=? AND day=?',[$next,$day]);
            Database::check($attendance && $attendance['available'] && !$this->db->one("SELECT id FROM bookings WHERE therapist_id=? AND status='berlangsung' AND id<>?",[$next,$id]),'Terapis pengganti harus sudah hadir, tersedia, dan tidak sedang menangani treatment lain.',409);
        }
        $oldName = $before['therapist_id'] ? ($this->db->one('SELECT name FROM users WHERE id=?',[$before['therapist_id']])['name'] ?? null) : null;
        $this->db->run('UPDATE bookings SET therapist_id=? WHERE id=?',[$next,$id]);
        if ($before['status'] === 'berlangsung') {
            $this->db->run('UPDATE attendance SET last_turn=? WHERE user_id=? AND day=?',[Database::stamp(),$next,$day]);
            if ($this->db->one('SELECT user_id FROM therapist_queue_order WHERE branch_id=? AND day=? LIMIT 1',[$before['branch_id'],$day])) {
                $order = array_values(array_filter(array_column($this->queue($before['branch_id'],$day),'id'),fn($uid)=>$uid !== $next));
                $this->storeQueue($before['branch_id'],$day,[...$order,$next]);
            }
        }
        $this->audit('Alokasi terapis reservasi diubah',['booking_id'=>$id,'status'=>$before['status'],
            'sebelum'=>['therapist_id'=>$before['therapist_id'],'name'=>$oldName],
            'sesudah'=>['therapist_id'=>$next,'name'=>$therapist['name'] ?? null]],$before['branch_id']);
        return ['booking'=>$this->booking($id)];
    }

    private function bookingAction(int $id, string $action, array $p): void
    {
        $this->allow($action === 'pay' ? 'pos' : 'reservations'); $b = $this->booking($id); $now = Database::now();
        if (in_array($action,['arrive','wash','start','finish'],true) && array_key_exists('time',$p)) {
            $this->allow('reservation_times');
            $now = $this->bookingMoment($b,$p['time']);
        }
        $stamp = $now->format('Y-m-d\TH:i:s');
        if ($action === 'wash') {
            $this->allow('reservation_times');
            $stamp = $this->bookingMoment($b,$p['time'] ?? Database::now()->format('H:i'),$b['wash_at'])->format('Y-m-d\TH:i:s');
            if ($stamp !== $b['wash_at']) {
                $this->db->run('UPDATE bookings SET wash_at=? WHERE id=?',[$stamp,$id]);
                $times = array_intersect_key($b,self::CLOCK_FIELDS);
                $this->audit('Jam reservasi diubah',['booking_id'=>$id,'sebelum'=>$times,'sesudah'=>array_replace($times,['wash_at'=>$stamp]),'changed_fields'=>['wash_at'],'source_action'=>'wash'],$b['branch_id']);
            }
            return;
        }
        if ($action === 'arrive') {
            if ($b['customer_arrived_at']) return;
            Database::check($b['status'] === 'menunggu','Kedatangan hanya dapat dicatat sebelum terapi dimulai.',409);
            Database::check(substr($b['planned'],0,10) === $now->format('Y-m-d'),'Catat kedatangan pada tanggal reservasi.');
            $this->db->run('UPDATE bookings SET customer_arrived_at=? WHERE id=?',[$stamp,$id]);
            $p = ['customer_arrived_at'=>$stamp];
        } elseif ($action === 'start') {
            Database::check($b['status'] === 'menunggu','Treatment sudah dimulai atau tidak dapat dimulai.',409);
            Database::check($b['customer_arrived_at'] !== null,'Catat Datang terlebih dahulu sebelum memulai terapi.',409);
            Database::check($now >= self::date($b['customer_arrived_at']),'Waktu mulai tidak boleh sebelum kedatangan.',409);
            Database::check($now->format('Y-m-d') === substr($b['planned'],0,10) && $now >= self::date($b['planned']),'Belum waktunya treatment.');
            Database::check($b['kind'] !== 'reservasi' || $now <= self::date($b['planned'])->modify('+15 minutes'),'Toleransi 15 menit terlewati. Tinjau dengan owner.',409);
            $end = $now->modify('+'.$b['duration'].' minutes');
            Database::check($now->format('H') >= 11 && $end->format('H') < 20 && $end->format('Y-m-d') === $now->format('Y-m-d'),'Treatment harus selesai sebelum pukul 20.00.');
            $candidate = array_replace($b,['planned' => $stamp,'block_end' => $end->format('Y-m-d\TH:i:s'),'room_end' => $end->format('Y-m-d\TH:i:s')]);
            $selected = null;
            foreach ($this->queue($b['branch_id'],$now->format('Y-m-d')) as $u) {
                if (($b['therapist_id'] && $b['therapist_id'] !== $u['id']) || !$u['arrived'] || !$u['available'] || $u['busy'] || !$this->qualified($u,$candidate)) { continue; }
                $candidate['therapist_id'] = $u['id'];
                if ($this->capacity($candidate,$id)) { $selected = $u['id']; break; }
            }
            Database::check($selected !== null,'Belum ada terapis hadir yang tersedia dan sesuai.',409);
            $this->db->run("UPDATE bookings SET status='berlangsung',therapist_id=?,actual_start=?,block_end=?,room_end=? WHERE id=?",[$selected,$stamp,$candidate['block_end'],$candidate['room_end'],$id]);
            $this->db->run('UPDATE attendance SET last_turn=? WHERE user_id=? AND day=?',[$stamp,$selected,$now->format('Y-m-d')]);
            $bid = $b['branch_id']; $day = $now->format('Y-m-d');
            if ($this->db->one('SELECT user_id FROM therapist_queue_order WHERE branch_id=? AND day=? LIMIT 1',[$bid,$day])) {
                $order = array_values(array_filter(array_column($this->queue($bid,$day),'id'),fn($uid) => $uid !== $selected));
                $this->storeQueue($bid,$day,[...$order,$selected]);
            }
        } elseif ($action === 'finish') {
            if ($b['status'] === 'selesai') { return; }
            Database::check($b['status'] === 'berlangsung','Treatment belum berlangsung.',409);
            Database::check($now >= self::date($b['actual_start']),'Waktu selesai tidak boleh sebelum waktu mulai.',409);
            $elapsed = ($now->getTimestamp()-self::date($b['actual_start'])->getTimestamp())/60;
            Database::check($elapsed >= $b['duration'] || ($this->user['role'] === 'owner' && !empty($p['reason'])),'Durasi belum terpenuhi. Owner dapat mencatat pengecualian dengan alasan.',409);
            $this->db->run("UPDATE bookings SET status='selesai',actual_end=? WHERE id=?",[$stamp,$id]);
        } elseif ($action === 'cancel') {
            Database::check($b['status'] === 'menunggu','Hanya treatment belum dimulai yang dapat dibatalkan.',409);
            $this->db->run("UPDATE bookings SET status='dibatalkan',cancellation_reason=? WHERE id=?",[Database::text($p['reason'] ?? null),$id]);
        } elseif ($action === 'pay') {
            if ($this->db->one('SELECT id FROM payments WHERE booking_id=?',[$id])) {
                Database::check(!array_key_exists('discount',$p) || $p['discount'] === $b['discount'],'Pembayaran sudah tersimpan. Diskon transaksi lunas tidak dapat diubah.',409);
                Database::check(!array_key_exists('addons',$p) || AddOnService::selection($p['addons'])===AddOnService::selection(AddOnService::lines($b)),'Pembayaran sudah tersimpan. Add On transaksi lunas tidak dapat diubah.',409);
                return;
            }
            Database::check($b['status'] !== 'dibatalkan','Transaksi dibatalkan tidak dapat dibayar.');
            Database::check(!array_key_exists('original_discount',$p) || $p['original_discount'] === $b['discount'],'Diskon transaksi sudah berubah. Muat ulang sebelum membayar.',409);
            if(array_key_exists('addons',$p)){
                Database::check(($p['original_addons_version'] ?? null)===$b['addons_version'],'Add On transaksi sudah berubah. Muat ulang sebelum membayar.',409);
                $addons=AddOnService::quote($this->db,$b['branch_id'],$p['addons'],AddOnService::lines($b));
                $b=AddOnService::save($this->db,$this,$b,$addons);
            }
            $discount = array_key_exists('discount',$p) ? Database::integer($p['discount'],0,$b['price']) : $b['discount'];
            $total = $b['price']-$discount;
            $payment = $this->paymentDetails($p, $b['branch_id'], $total);
            $this->db->run('UPDATE bookings SET discount=? WHERE id=?',[$discount,$id]);
            $this->db->run('INSERT INTO payments(booking_id,method,amount,tendered,reference,cash_id,created_by,created_at) VALUES(?,?,?,?,?,?,?,?)',[$id,$payment['method'],$total,$payment['tendered'],$payment['reference'],$payment['cash_id'],$this->user['id'],Database::stamp()]);
            if ($discount !== $b['discount']) $this->audit('Diskon pembayaran dicatat',['booking_id'=>$id,'sebelum'=>$b['discount'],'sesudah'=>$discount,'harga'=>$b['price'],'total'=>$total],$b['branch_id']);
            $p['discount'] = $discount; $p['total'] = $total;
        }
        $this->audit('Treatment: '.$action,['id' => $id]+$p,$b['branch_id']);
    }




    private function cashTotal(array $c): int
    {
        return $c['opening'] + $this->db->one('SELECT coalesce(sum(amount),0) n FROM payments WHERE cash_id=?',[$c['id']])['n'] + $this->db->one('SELECT coalesce(sum(amount),0) n FROM gift_vouchers WHERE cash_id=?',[$c['id']])['n'] + $this->db->one('SELECT coalesce(sum(amount),0) n FROM movements WHERE cash_id=?',[$c['id']])['n'];
    }

    private function cashPending(int $branch): array
    {
        return $this->db->one("SELECT coalesce(sum(CASE WHEN b.status='berlangsung' THEN 1 ELSE 0 END),0) active_treatments,coalesce(sum(CASE WHEN p.id IS NULL THEN 1 ELSE 0 END),0) unpaid_bookings FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE b.branch_id=? AND b.status!='dibatalkan' AND (b.status='berlangsung' OR substr(b.planned,1,10)<=?)",[$branch,Database::now()->format('Y-m-d')]);
    }

    private function cash(array $p): void
    {
        $this->allow('cash'); $bid = $this->branch($p['branch_id'] ?? null); $action = $p['action'] ?? '';
        $c = $this->db->one('SELECT * FROM cash WHERE branch_id=? AND closed_at IS NULL',[$bid]);
        if ($action === 'open') {
            Database::check(!$c,'Sesi kas masih terbuka.',409);
            $closer = $this->db->one("SELECT id FROM users WHERE id=? AND active=1 AND (role='owner' OR (role='kasir' AND branch_id=?))",[$p['closer_id'] ?? null,$bid]);
            Database::check((bool) $closer,'Pilih kasir penutup yang bertugas terakhir.');
            $this->db->run('INSERT INTO cash(branch_id,day,opening,opened_by,closer_id) VALUES(?,?,?,?,?)',[$bid,Database::now()->format('Y-m-d'),Database::integer($p['opening'] ?? null),$this->user['id'],$closer['id']]);
        } elseif ($action === 'close') {
            Database::check((bool) $c,'Tidak ada sesi kas terbuka.');
            Database::check($this->user['role'] === 'owner' || $this->user['id'] === $c['closer_id'],'Hanya kasir penutup atau owner dapat menutup kas.',403);
            $pending = $this->cashPending($bid);
            Database::check(($pending['active_treatments']===0 && $pending['unpaid_bookings']===0) || ($p['confirm_pending'] ?? false)===true,'Masih ada treatment aktif atau tagihan belum dibayar. Konfirmasikan bahwa Anda yakin menutup sesi kas dengan meninggalkannya.',409);
            $expected = $this->cashTotal($c); $actual = Database::integer($p['actual'] ?? null);
            $reason = $actual !== $expected ? Database::text($p['reason'] ?? null) : substr((string) ($p['reason'] ?? ''),0,160);
            $this->db->run('UPDATE cash SET closed_at=?,actual=?,expected=?,reason=?,closer_id=? WHERE id=?',[Database::stamp(),$actual,$expected,$reason,$this->user['id'],$c['id']]);
            $p['cash_id']=$c['id']; $p['pending']=$pending;
        } elseif ($action === 'movement') {
            $this->allow('cash_movements'); Database::check((bool) $c,'Buka sesi kas terlebih dahulu.');
            $amount = Database::integer($p['amount'] ?? null,-1000000000); Database::check($amount !== 0,'Nominal tidak boleh nol.');
            $this->db->run('INSERT INTO movements(cash_id,amount,reason,created_by,created_at) VALUES(?,?,?,?,?)',[$c['id'],$amount,Database::text($p['reason'] ?? null),$this->user['id'],Database::stamp()]);
        } else { throw new HttpException(400,'Aksi kas tidak valid.'); }
        $this->audit('Kas: '.$action,$p,$bid);
    }

    private function export(Request $request): Response
    {
        $this->allow('reports', 2); $bid = $this->branch((int) $request->query->get('branch',$this->defaultBranch()));
        $rows = $this->db->rows("SELECT b.id,b.customer,b.service_name,b.duration,b.planned,b.status,b.price,b.discount,p.method,p.amount,p.created_at AS paid_at,'treatment' AS type,NULL AS voucher_code,b.customer_arrived_at,b.wash_at,b.actual_start,b.actual_end,coalesce(b.base_price,b.price) AS base_price,b.addons FROM bookings b LEFT JOIN payments p ON p.booking_id=b.id WHERE b.branch_id=?
            UNION ALL SELECT v.id,v.customer,'Gift Voucher',0,v.created_at,'terjual',v.amount,0,v.method,v.amount,v.created_at,'gift-voucher',v.code,NULL,NULL,NULL,NULL,v.amount,'[]' FROM gift_vouchers v WHERE v.branch_id=? ORDER BY planned,id",[$bid,$bid]);
        $out = fopen('php://temp','r+'); fwrite($out,"\xEF\xBB\xBF");
        $headers=['id','customer','service_name','duration','planned','status','price','discount','method','amount','paid_at','type','voucher_code','customer_arrived_at','wash_at','actual_start','actual_end','base_price','addon_total','addons'];fputcsv($out,$headers);
        foreach ($rows as $r) {
            $lines=AddOnService::lines($r);$r['addon_total']=AddOnService::total($lines);
            $r['addons']=implode('; ',array_map(fn($a)=>$a['name'].' x'.$a['quantity'].' @'.$a['unit_price'],$lines));
            fputcsv($out,array_map(fn($key) => is_string($r[$key]) && preg_match('/^[=+@\-\t\r]/',$r[$key]) ? "'".$r[$key] : $r[$key],$headers));
        }
        rewind($out); $content = stream_get_contents($out); fclose($out);
        return new Response($content,200,['Content-Type' => 'text/csv; charset=utf-8','Content-Disposition' => 'attachment; filename="kamalaya-transaksi.csv"']);
    }

    private function backup(): Response
    {
        $this->allow('backup', 1);
        // A full database contains every branch and credential hash; only Owner can download it.
        $this->roles('owner');
        $extension = $this->db->connection['driver'] === 'sqlite' ? 'sqlite3' : 'sql';
        $path = dirname(__DIR__).'/var/backup-'.bin2hex(random_bytes(8)).'.'.$extension;
        try {
            if ($this->db->isMySql()) MySqlTransfer::backup($this->db, $path);
            elseif ($this->db->isPostgres()) PostgresTransfer::backup($this->db, $path);
            else $this->db->pdo->exec('VACUUM INTO '.$this->db->pdo->quote($path));
            return new Response(file_get_contents($path),200,['Content-Type' => 'application/octet-stream','Content-Disposition' => 'attachment; filename="kamalaya-backup.'.$extension.'"']);
        } finally { if (is_file($path)) { unlink($path); } }
    }
}
