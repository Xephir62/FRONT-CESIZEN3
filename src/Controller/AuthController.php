<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Psr\Log\LoggerInterface;

final class AuthController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(Request $request): RedirectResponse
    {
        $session = $request->getSession();
        $userRole = $session->get('user_role');

        if ($userRole === 'ROLE_ADMIN') {
            return $this->redirectToRoute('app_admin_accueil');
        } elseif ($userRole === 'ROLE_USER') {
            return $this->redirectToRoute('app_accueil');
        }

        return $this->redirectToRoute('app_login');
    }

    #[Route('/connexion', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(Request $request, HttpClientInterface $httpClient): Response
    {
        $error = null;

        if ($request->isMethod('POST')) {
            $email = (string) $request->request->get('email');
            $password = (string) $request->request->get('password');

            try {


                $response = $httpClient->request('POST', rtrim($this->getParameter('backend_api_base'), '/') . '/login_check', [
                    'timeout' => 5,
                    'json' => [
                        'username' => $email,
                        'email' => $email,
                        'password' => $password,
                    ],
                ]);

                if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                    $body = $response->toArray(false);
                    if (isset($body['token'])) {
                        $request->getSession()->set('auth_token', $body['token']);

                        $userRole = $this->extractRoleFromJWT($body['token']);
                        if ($userRole) {
                            $request->getSession()->set('user_role', $userRole);
                            return $this->redirectToRoute('app_home');
                        }
                    }

                    $error = 'Rôle non trouvé dans le token JWT';
                } else {
                    $error = $response->getContent(false);
                }
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
            }
        }

        if ($request->isMethod('POST') && $error !== null) {
            $this->addFlash('error', $error);
            return $this->redirectToRoute('app_login');
        }

        $flashError = null;
        return $this->render('auth/login.html.twig', [
            'error' => $error ?? $flashError,
        ]);
    }

    #[Route('/inscription', name: 'app_register', methods: ['GET', 'POST'])]
    public function register(Request $request, HttpClientInterface $httpClient, LoggerInterface $logger): Response
    {
        $error = null;
        $success = null;

        if ($request->isMethod('POST')) {
            $nom = (string) $request->request->get('nom');
            $prenom = (string) $request->request->get('prenom');
            $telephone = (string) $request->request->get('telephone');
            $email = (string) $request->request->get('email');
            $ageRaw = $request->request->get('age');
            $age = null;
            if ($ageRaw !== null && is_numeric($ageRaw)) {
                $age = (int) $ageRaw;
            }
            $pseudo = (string) $request->request->get('pseudo');
            $password = (string) $request->request->get('password');

            if (empty($nom) || empty($prenom) || empty($telephone) || empty($email) || empty($pseudo) || empty($password)) {
                $error = 'Tous les champs doivent être remplis';
            } else {
                try {
                    $payload = [
                        'nom' => $nom,
                        'prenom' => $prenom,
                        'telephone' => $telephone,
                        'email' => $email,
                        'pseudo' => $pseudo,
                        'plainPassword' => $password,
                    ];
                    if ($age !== null) {
                        $payload['age'] = $age;
                    }

                    $logger->info('Registration payload', $payload);

                    $response = $httpClient->request('POST', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs', [
                        'timeout' => 10,
                        'json' => $payload,
                    ]);

                    if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                        return $this->redirectToRoute('app_login');
                    } else {
                        $error = $response->getContent(false);
                    }
                } catch (\Throwable $exception) {
                    $error = $exception->getMessage();
                }
            }
        }

        return $this->render('auth/register.html.twig', [
            'error' => $error,
            'success' => $success,
        ]);
    }

    #[Route('/logout', name: 'app_logout', methods: ['GET'])]
    public function logout(Request $request): RedirectResponse
    {
        $request->getSession()->invalidate();
        return $this->redirectToRoute('app_login');
    }

    /**
     * Decode JWT and extract the primary role
     * JWT format: header.payload.signature
     */
    private function extractRoleFromJWT(string $token): ?string
    {
        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }

            $payload = $parts[1];
            $payload .= str_repeat('=', 4 - strlen($payload) % 4);
            $decoded = json_decode(base64_decode($payload), true);

            if (isset($decoded['roles']) && is_array($decoded['roles']) && count($decoded['roles']) > 0) {
                if (in_array('ROLE_ADMIN', $decoded['roles'])) {
                    return 'ROLE_ADMIN';
                }
                return $decoded['roles'][0];
            }

            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
