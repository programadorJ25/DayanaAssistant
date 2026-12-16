<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GoogleOAuthService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class GoogleAuthController extends Controller
{
    /**
     * Enlace firmado y temporal (lo genera /drive conectar en Telegram).
     * La firma (middleware "signed") garantiza que solo lo abre quien
     * recibió el enlace; además se verifica que sea el administrador.
     */
    public function connect(Request $request, GoogleOAuthService $oauth)
    {
        $user = User::find((int) $request->query('u'));

        if (!$user) {
            abort(403);
        }

        try {
            return redirect()->away($oauth->authorizationUrl($user));
        } catch (InvalidArgumentException $e) {
            return $this->page($e->getMessage(), 403);
        }
    }

    public function callback(Request $request, GoogleOAuthService $oauth)
    {
        if ($request->filled('error')) {
            return $this->page(
                'Google canceló la autorización. Puedes intentarlo de nuevo con /drive conectar.',
                400
            );
        }

        try {
            $connection = $oauth->handleCallback(
                (string) $request->query('state', ''),
                (string) $request->query('code', '')
            );
        } catch (InvalidArgumentException $e) {
            return $this->page($e->getMessage(), 400);
        } catch (\Throwable $e) {
            Log::warning('Dayana Google callback failed', [
                'type' => get_class($e),
            ]);

            return $this->page(
                'No pude completar la conexión con Google. Intenta de nuevo.',
                500
            );
        }

        return $this->page(
            'Google Drive conectado'
            . ($connection->google_email ? " ({$connection->google_email})" : '')
            . '. Ya puedes volver a Telegram.'
        );
    }

    protected function page(string $message, int $status = 200): Response
    {
        $html = '<!doctype html><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Dayana Assistant</title>'
            . '<body style="font-family:sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem">'
            . '<h2>Dayana Assistant</h2><p>' . e($message) . '</p></body>';

        return response($html, $status)
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
