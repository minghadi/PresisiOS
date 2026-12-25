<?php
namespace App;

use Symfony\Component\HttpFoundation\{Request, Response, JsonResponse};
use Symfony\Component\HttpKernel\Exception\{HttpException,HttpExceptionInterface};

class ApiController
{
    public function __construct(private Database $db, private Operations $operations, private AiService $ai, private HrService $hr, private CustomerService $customers, private CatalogService $catalog) {}

    public function handle(Request $request, string $path): Response
    {
        $session = $request->getSession();
        try {
            $user = $this->db->one('SELECT id,name,email,role,branch_id,active,version FROM users WHERE id=?', [$session->get('uid', 0)]);
            if ($user && (!$user['active'] || $session->get('version') !== $user['version'])) {
                $session->invalidate();
                $user = null;
            }
            $this->operations->user = $user;
            if (!$request->isMethod('GET')) {
                $limit = $path === 'customers/import' || preg_match('#^branches(?:/\d+)?$#',$path) ? 3000000 : 64000;
                Database::check(strlen($request->getContent()) <= $limit, 'Data formulir terlalu besar.', 413);
                Database::check($session->has('csrf') && hash_equals($session->get('csrf'), $request->headers->get('X-CSRF-Token', '')), 'Sesi formulir berakhir. Muat ulang halaman.', 403);
                $origin = $request->headers->get('Origin');
                $frontend = $_ENV['FRONTEND_ORIGIN'] ?? getenv('FRONTEND_ORIGIN') ?: 'http://127.0.0.1:4180';
                Database::check(!$origin || in_array($origin, [$request->getSchemeAndHttpHost(), $frontend], true), 'Asal permintaan tidak diizinkan.', 403);
                Database::check(str_starts_with($request->headers->get('Content-Type', ''), 'application/json'), 'Gunakan JSON.', 415);
                $payload = json_decode($request->getContent());
                Database::check($payload instanceof \stdClass, 'Data formulir tidak valid.');
                $payload = json_decode($request->getContent(), true);
                $this->db->begin();
            } else {
                $payload = [];
            }
            if (!in_array($path, ['bootstrap', 'setup', 'login'], true)) {
                Database::check($user !== null, 'Silakan masuk kembali.', 401);
            }
            if ($path === 'studio' || str_starts_with($path, 'studio/')) {
                throw new HttpException(410, 'Fitur Content Studio telah dihapus.');
            } elseif ($path === 'whatsapp' || str_starts_with($path,'whatsapp/')) {
                $result = (new WhatsAppService($this->db,$this->operations))->dispatch($request,$path,$payload);
            } elseif ($path === 'inventory' || str_starts_with($path,'inventory/')) {
                $result = (new InventoryService($this->db,$this->operations))->dispatch($request,$path,$payload);
            } elseif ($path === 'branches' || str_starts_with($path,'branches/')) {
                $result = (new BranchService($this->db,$this->operations))->dispatch($request,$path,$payload);
            } elseif ($path === 'catalog') {
                $result = $this->catalog->dispatch($request, $payload);
            } elseif ($path === 'customers' || str_starts_with($path, 'customers/')) {
                $result = $this->customers->dispatch($request, $path, $payload);
            } elseif ($path === 'hrd' || str_starts_with($path, 'hrd/')) {
                $result = $this->hr->dispatch($request, $path, $payload);
            } elseif (str_starts_with($path, 'ai/') || str_starts_with($path, 'integrations')) {
                $result = $this->ai->dispatch($request, $path, $payload);
            } else {
                $result = $this->operations->dispatch($request, $path, $payload);
            }
            $this->db->finish(true);
            $response = $result instanceof Response ? $result : new JsonResponse($result);
        } catch (\Throwable $e) {
            $this->db->finish(false);
            $code = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            if ($e instanceof \PDOException && (str_starts_with((string)$e->getCode(), '23') || in_array((string)$e->getCode(), ['40001','40P01','55P03'], true) || ($this->db->isMySql() && in_array($e->errorInfo[1] ?? 0, [1205,1213], true)))) {
                $code = 409;
            }
            $message = match ($code) {
                500 => 'Penyimpanan gagal. Silakan coba kembali.',
                409 => $e instanceof \PDOException ? 'Data sudah ada atau berubah. Muat ulang sebelum mencoba kembali.' : $e->getMessage(),
                default => $e->getMessage(),
            };
            if ($code === 500) { error_log((string) $e); }
            $response = new JsonResponse(['error' => $message], $code);
        }
        $response->headers->add(['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'same-origin']);
        return $response;
    }
}
