<?php
namespace App;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HrService
{
    public function __construct(private Database $db, private Operations $operations) {}

    public function dispatch(Request $request, string $path, array $p): array
    {
        $feature = match ($path) { 'hrd/settings' => 'hrd-settings', 'hrd/commissions' => 'hrd_commissions', 'hrd/violations' => 'hrd_violations', default => 'hrd' };
        $this->operations->allow($feature, $request->isMethod('GET') ? 1 : 2);
        if (in_array($path, ['hrd/commissions','hrd/violations'], true)) $this->operations->allow('hrd', 1);
        $branch = $request->isMethod('GET')
            ? (int) $request->query->get('branch', $this->operations->defaultBranch())
            : ($p['branch_id'] ?? null);
        $branch = $this->operations->branch($branch);
        if ($request->isMethod('GET')) {
            if ($path === 'hrd/settings') {
                return ['rates' => $this->rates($branch), 'defaults' => $this->rateOn([], '1970-01-01'), 'today' => Database::now()->format('Y-m-d')];
            }
            if ($path === 'hrd') return $this->report($request, $branch);
        } elseif ($path === 'hrd/settings') {
            Database::check(!array_key_exists('commission_basis_points',$p), 'Komisi diatur per terapis melalui StaffComm, bukan pengaturan uang harian.');
            $day = $this->day($p['effective_from'] ?? null);
            $rate = $this->rateOn($this->rates($branch),$day)['commission_basis_points'];
            $daily = Database::integer($p['daily_allowance'] ?? null);
            $this->db->run('INSERT INTO hrd_rates(branch_id,effective_from,commission_basis_points,daily_allowance,updated_by,updated_at) VALUES(?,?,?,?,?,?) ON CONFLICT(branch_id,effective_from) DO UPDATE SET commission_basis_points=excluded.commission_basis_points,daily_allowance=excluded.daily_allowance,updated_by=excluded.updated_by,updated_at=excluded.updated_at', [$branch,$day,$rate,$daily,$this->operations->user['id'],Database::stamp()]);
            $this->operations->audit('HRD: tarif diperbarui', ['berlaku_mulai' => $day], $branch);
            return ['ok' => true];
        } elseif ($path === 'hrd/commissions') {
            $id = Database::integer($p['therapist_id'] ?? null,1);
            Database::check((bool)$this->db->one("SELECT id FROM users WHERE id=? AND branch_id=? AND role='terapis'",[$id,$branch]), 'Terapis tidak ditemukan di cabang ini.',404);
            $day = $this->day($p['effective_from'] ?? null);
            $rate = Database::integer($p['commission_basis_points'] ?? null,0,10000);
            $before = $this->commissionOn($this->commissions($branch),$id,$day);
            $this->db->run('INSERT INTO hrd_therapist_commissions(user_id,effective_from,commission_basis_points,updated_by,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(user_id,effective_from) DO UPDATE SET commission_basis_points=excluded.commission_basis_points,updated_by=excluded.updated_by,updated_at=excluded.updated_at',[$id,$day,$rate,$this->operations->user['id'],Database::stamp()]);
            $this->operations->audit('HRD: komisi terapis diperbarui',['therapist_id'=>$id,'berlaku_mulai'=>$day,'sebelum'=>$before,'sesudah'=>$rate],$branch);
            return ['ok'=>true];
        } elseif ($path === 'hrd/violations') {
            $key = Database::text($p['request_key'] ?? null, 80);
            $existing = $this->db->one('SELECT id,branch_id FROM hrd_violations WHERE request_key=?', [$key]);
            if ($existing) {
                $this->operations->branch($existing['branch_id']);
                return ['id' => $existing['id']];
            }
            $employee = Database::integer($p['employee_id'] ?? null, 1);
            Database::check((bool) $this->db->one('SELECT id FROM users WHERE id=? AND branch_id=?', [$employee,$branch]), 'Pegawai tidak ditemukan di cabang ini.', 404);
            $day = $this->day($p['occurred_on'] ?? null);
            $description = Database::text($p['description'] ?? null, 2000);
            $amount = Database::integer($p['amount'] ?? null);
            $id = $this->db->run('INSERT INTO hrd_violations(request_key,branch_id,employee_id,occurred_on,description,amount,created_by,created_at) VALUES(?,?,?,?,?,?,?,?)', [$key,$branch,$employee,$day,$description,$amount,$this->operations->user['id'],Database::stamp()]);
            $this->operations->audit('HRD: pelanggaran dicatat', ['id' => $id], $branch);
            return ['id' => $id];
        }
        throw new HttpException(404, 'Halaman StaffComm tidak ditemukan.');
    }

    private function day(mixed $value): string
    {
        Database::check(is_string($value) && (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value), 'Tanggal tidak valid.');
        return Operations::date($value.'T00:00')->format('Y-m-d');
    }

    private function rates(int $branch): array
    {
        return $this->db->rows('SELECT r.*,u.name AS updated_by_name FROM hrd_rates r JOIN users u ON u.id=r.updated_by WHERE r.branch_id=? ORDER BY r.effective_from DESC', [$branch]);
    }

    private function rateOn(array $rates, string $day): array
    {
        foreach ($rates as $rate) {
            if ($rate['effective_from'] <= $day) return $rate;
        }
        return ['commission_basis_points' => 2500, 'daily_allowance' => 25000];
    }

    private function commissions(int $branch): array
    {
        return $this->db->rows("SELECT r.*,u.name AS therapist_name,c.name AS updated_by_name FROM hrd_therapist_commissions r JOIN users u ON u.id=r.user_id JOIN users c ON c.id=r.updated_by WHERE u.branch_id=? AND u.role='terapis' ORDER BY r.effective_from DESC,r.user_id",[$branch]);
    }

    private function commissionOn(array $rates, int $id, string $day): int
    {
        foreach ($rates as $rate) {
            if ($rate['user_id'] === $id && $rate['effective_from'] <= $day) return $rate['commission_basis_points'];
        }
        return 2500;
    }

    private function report(Request $request, int $branch): array
    {
        $now = Database::now();
        $from = $this->day($request->query->get('from', $now->format('Y-m-01')));
        $to = $this->day($request->query->get('to', $now->modify('last day of this month')->format('Y-m-d')));
        Database::check($from <= $to, 'Tanggal awal harus sebelum atau sama dengan tanggal akhir.');
        $employees = $this->db->rows('SELECT id,name,role,active FROM users WHERE branch_id=? ORDER BY name,id', [$branch]);
        $therapists = array_values(array_filter($employees, fn($u) => $u['role'] === 'terapis'));
        $commissions = $this->commissions($branch);
        foreach ($therapists as &$therapist) {
            $therapist['commission_basis_points'] = $this->commissionOn($commissions,$therapist['id'],$now->format('Y-m-d'));
        } unset($therapist);
        $filter = $request->query->get('therapist', '');
        Database::check($filter === '' || (is_string($filter) && ctype_digit($filter) && (int) $filter > 0), 'Terapis tidak valid.');
        $selected = $filter === '' ? $therapists : array_values(array_filter($therapists, fn($u) => $u['id'] === (int) $filter));
        Database::check($filter === '' || (bool) $selected, 'Terapis tidak ditemukan di cabang ini.', 404);
        $rates = $this->rates($branch);
        $until = Operations::date($to.'T00:00')->modify('+1 day')->format('Y-m-d\TH:i:s');
        $bookings = $this->db->rows("SELECT b.id,b.therapist_id,b.service_name,b.duration,b.customer,b.actual_end,b.price,b.base_price,b.addons,b.addons_version,p.amount FROM bookings b JOIN payments p ON p.booking_id=b.id WHERE b.branch_id=? AND b.status='selesai' AND b.actual_end>=? AND b.actual_end<? ORDER BY b.actual_end,b.id", [$branch,$from.'T00:00:00',$until]);
        $bookings=array_map([AddOnService::class,'present'],$bookings);
        $attendance = $this->db->rows('SELECT a.user_id,a.day FROM attendance a JOIN users u ON u.id=a.user_id WHERE u.branch_id=? AND a.day BETWEEN ? AND ? ORDER BY a.day', [$branch,$from,$to]);
        $violations = $this->db->rows('SELECT v.*,u.name AS employee_name,u.role AS employee_role,c.name AS created_by_name FROM hrd_violations v JOIN users u ON u.id=v.employee_id JOIN users c ON c.id=v.created_by WHERE v.branch_id=? AND v.occurred_on BETWEEN ? AND ? ORDER BY v.occurred_on DESC,v.id DESC', [$branch,$from,$to]);
        $summaries = [];
        foreach ($selected as $therapist) {
            $treatments = [];
            foreach ($bookings as $b) {
                if ($b['therapist_id'] !== $therapist['id']) continue;
                $b['commission_basis_points'] = $this->commissionOn($commissions,$therapist['id'],substr($b['actual_end'],0,10));
                $b['basis_amount'] = $b['price'];
                $b['commission'] = intdiv($b['basis_amount'] * $b['commission_basis_points'] + 5000, 10000);
                $treatments[] = $b;
            }
            $days = [];
            foreach ($attendance as $a) {
                if ($a['user_id'] !== $therapist['id']) continue;
                $rate = $this->rateOn($rates, $a['day']);
                $days[] = ['day' => $a['day'], 'allowance' => $rate['daily_allowance']];
            }
            $fines = array_values(array_filter($violations, fn($v) => $v['employee_id'] === $therapist['id']));
            $commission = array_sum(array_column($treatments, 'commission'));
            $daily = array_sum(array_column($days, 'allowance'));
            $fine = array_sum(array_column($fines, 'amount'));
            $summaries[] = ['therapist' => $therapist, 'treatment_count' => count($treatments), 'basis_amount' => array_sum(array_column($treatments,'basis_amount')), 'commission' => $commission, 'attendance_days' => count($days), 'daily_allowance' => $daily, 'fines' => $fine, 'estimated_total' => $commission+$daily-$fine, 'treatments' => $treatments, 'attendance' => $days, 'violations' => $this->operations->can('hrd_violations') ? $fines : []];
        }
        return ['from' => $from, 'to' => $to, 'employees' => $employees, 'therapists' => $therapists, 'commission_history' => $commissions, 'summaries' => $summaries, 'violations' => $this->operations->can('hrd_violations') ? $violations : [], 'as_of' => Database::stamp()];
    }
}
