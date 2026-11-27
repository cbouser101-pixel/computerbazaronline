<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Env;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Security\CsrfGuard;

final class AuthController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function showLogin(Request $req): Response
    {
        if ($this->c->auth->user() !== null) {
            return Response::redirect('/');
        }
        $userCount = $this->c->auth->userCount();
        $notice = $req->query('logged_out') === '1' ? 'You have been signed out cleanly.' : '';
        $error = (string) ($_SESSION['flash_err'] ?? '');
        unset($_SESSION['flash_err']);

        $seedUser = Env::get('DASHBOARD_ADMIN_USER', '');
        $seedPass = Env::get('DASHBOARD_ADMIN_PASSWORD', '');
        $canBootstrap = preg_match('/^[A-Za-z0-9_.@-]{3,80}$/', $seedUser) === 1 && strlen($seedPass) >= 12;

        return Response::html($this->c->view->render('auth/login', [
            'pageTitle' => 'Sign in',
            'appName' => (string) $this->c->appConfig->get('name'),
            'csrfToken' => CsrfGuard::token(),
            'error' => $error,
            'notice' => $notice,
            'needsSetup' => $userCount === 0,
            'canBootstrap' => $canBootstrap,
            'cspNonce' => $this->c->cspNonce,
        ], null));
    }

    public function handleLogin(Request $req): Response
    {
        if ($this->c->auth->user() !== null) {
            return Response::redirect('/');
        }
        $username = $req->postString('username');
        $password = (string) $req->post('password', '');
        $ip = $req->ip();

        $res = $this->c->auth->attemptLogin($username, $password, $ip);
        if (!$res['ok']) {
            $this->c->auditRepo->log(null, $username, 'login_failed', 'auth', '', ['reason' => $res['error']], $ip);
            $_SESSION['flash_err'] = $res['error'];
            return Response::redirect('/login');
        }

        $user = $res['user'] ?? [];
        $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? $username), 'login_success', 'auth', (string) ($user['id'] ?? ''), [], $ip);
        return Response::redirect('/');
    }

    public function handleLogout(Request $req): Response
    {
        $user = $this->c->auth->user();
        if ($user !== null) {
            $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'logout', 'auth', (string) $user['id'], [], $req->ip());
        }
        $this->c->auth->destroySession();
        return Response::redirect('/login?logged_out=1');
    }
}
