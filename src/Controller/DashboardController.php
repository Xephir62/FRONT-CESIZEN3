<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class DashboardController extends AbstractController
{
    #[Route('/accueil', name: 'app_accueil', methods: ['GET'])]
    public function accueil(Request $request, HttpClientInterface $httpClient): Response
    {
        $resources = [];
        $lastError = null;
        $token = $request->getSession()->get('auth_token');
        $options = ['timeout' => 5];

        if ($token) {
            $options['headers'] = ['Authorization' => 'Bearer ' . $token];
        }

        try {
            $response = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . '/ressources', $options);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $resources = $this->normalizeRessourceList($this->extractCollection($response->toArray()));
            } else {
                try {
                    $content = (string) $response->getContent(false);
                } catch (\Throwable $e) {
                    $content = '[non-readable response]';
                }
                $lastError = sprintf('[ressources] HTTP %d: %s', $response->getStatusCode(), $content);
            }
        } catch (\Throwable $e) {
            $lastError = $e->getMessage();
        }

        return $this->render('dashboard/accueil.html.twig', [
            'resources' => $resources,
            'fetch_error' => $lastError,
        ]);
    }

    #[Route('/parametres', name: 'app_user_settings', methods: ['GET', 'POST'])]
    public function userSettings(Request $request, HttpClientInterface $httpClient): Response
    {
        $error = null;
        $success = null;
        $user = [];

        $token = $request->getSession()->get('auth_token');
        if (!$token) {
            return $this->redirectToRoute('app_login');
        }

        $jwtPayload = $this->decodeJwtPayload((string) $token);
        $userId = $this->extractUserIdFromJWT((string) $token);
        $identityHints = array_values(array_filter([
            is_string($jwtPayload['email'] ?? null) ? (string) $jwtPayload['email'] : null,
            is_string($jwtPayload['username'] ?? null) ? (string) $jwtPayload['username'] : null,
            is_string($jwtPayload['sub'] ?? null) ? (string) $jwtPayload['sub'] : null,
            is_string($jwtPayload['user_identifier'] ?? null) ? (string) $jwtPayload['user_identifier'] : null,
        ]));

        $user = $this->findUserFromCollection($httpClient, $token, $identityHints);
        if ($userId === null && isset($user['id']) && is_numeric($user['id'])) {
            $userId = (int) $user['id'];
        }

        if ($request->isMethod('POST')) {
            $data = [
                'nom' => trim((string) $request->request->get('nom')),
                'prenom' => trim((string) $request->request->get('prenom')),
                'telephone' => trim((string) $request->request->get('telephone')),
                'email' => trim((string) $request->request->get('email')),
                'pseudo' => trim((string) $request->request->get('pseudo')),
            ];

            $optionalAge = $request->request->get('age');
            if ($optionalAge !== null && $optionalAge !== '' && is_numeric($optionalAge)) {
                $data['age'] = (int) $optionalAge;
            }

            if ($data['nom'] === '' || $data['prenom'] === '' || $data['email'] === '' || $data['pseudo'] === '') {
                $error = 'Les champs nom, prénom, email et pseudo sont obligatoires.';
            } elseif ($userId === null) {
                $error = 'Impossible de retrouver votre compte pour enregistrer les modifications.';
            } else {
                try {
                    $options = [
                        'json' => $data,
                        'timeout' => 5,
                    ];

                    if ($token) {
                        $options['headers'] = ['Authorization' => 'Bearer ' . $token];
                    }

                    $response = $httpClient->request('PUT', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $userId, $options);

                    if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                        $success = 'Vos données ont bien été mises à jour.';
                        $user = array_merge($user, $data);
                    } else {
                        $error = $response->getContent(false);
                    }
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }

        if ($user === [] && $userId !== null) {
            try {
                $options = ['timeout' => 5];
                if ($token) {
                    $options['headers'] = ['Authorization' => 'Bearer ' . $token];
                }

                $response = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $userId, $options);
                if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                    $user = $response->toArray();
                } else {
                    $error = $error ?? $response->getContent(false);
                }
            } catch (\Throwable $e) {
                $error = $error ?? $e->getMessage();
            }
        } elseif ($user === [] && $userId === null) {
            $error = $error ?? 'Impossible de charger votre profil.';
        }

        return $this->render('dashboard/parametres.html.twig', [
            'user' => $user,
            'error' => $error,
            'success' => $success,
        ]);
    }

    #[Route('/admin/accueil', name: 'app_admin_accueil', methods: ['GET'])]
    public function adminAccueil(): Response
    {
        return $this->render('dashboard/admin_accueil.html.twig');
    }

    #[Route('/admin/users', name: 'app_admin_users', methods: ['GET'])]
    public function users(Request $request, HttpClientInterface $httpClient): Response
    {
        $users = [];
        $exercices = [];
        $lastError = null;
        $token = $request->getSession()->get('auth_token');
        $options = ['timeout' => 5];
        if ($token) {
            $options['headers'] = ['Authorization' => 'Bearer ' . $token];
        }

        try {
            $response = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs', $options);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $users = $this->extractCollection($response->toArray());
            } else {
                $content = '';
                try {
                    $content = (string) $response->getContent(false);
                } catch (\Throwable $e) {
                    $content = '[non-readable response]';
                }
                $lastError = sprintf('[users] HTTP %d: %s', $response->getStatusCode(), $content);
            }

            foreach (['/exercices?pagination=false', '/exercices'] as $endpoint) {
                if (!empty($exercices)) {
                    break;
                }

                try {
                    $responseExercices = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . $endpoint, $options);
                    if ($responseExercices->getStatusCode() >= 200 && $responseExercices->getStatusCode() < 300) {
                        $exercices = $this->normalizeExerciceList($this->extractCollection($responseExercices->toArray()));
                    } else {
                        $contentEx = '';
                        try {
                            $contentEx = (string) $responseExercices->getContent(false);
                        } catch (\Throwable $e) {
                            $contentEx = '[non-readable response]';
                        }
                        if ($lastError === null) {
                            $lastError = sprintf('[exercices] HTTP %d: %s', $responseExercices->getStatusCode(), $contentEx);
                        } else {
                            $lastError .= ' | ' . sprintf('[exercices] HTTP %d: %s', $responseExercices->getStatusCode(), $contentEx);
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('[dashboard] exercices fetch failed: ' . $e->getMessage());
                    if ($lastError === null) {
                        $lastError = '[exercices] ' . $e->getMessage();
                    } else {
                        $lastError .= ' | [exercices] ' . $e->getMessage();
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('[dashboard] users fetch failed: ' . $e->getMessage());
            $lastError = $e->getMessage();
        }

        return $this->render('dashboard/users.html.twig', [
            'users' => $users,
            'exercices' => $exercices,
            'fetch_error' => $lastError,
            'user_stats' => $this->computeUserStats($users),
        ]);
    }

    private function computeUserStats(array $users): array
    {
        $total = count($users);
        $roles = [];
        $ages = [];
        $registrations = [];

        foreach ($users as $u) {
            if (!is_array($u)) {
                continue;
            }

            $role = null;
            if (isset($u['roles']) && is_array($u['roles']) && count($u['roles']) > 0) {
                $candidate = $u['roles'][0];
                if (is_array($candidate)) {
                    $role = isset($candidate['name']) ? (string) $candidate['name'] : json_encode($candidate);
                } else {
                    $role = (string) $candidate;
                }
            } elseif (isset($u['role']) && $u['role']) {
                if (is_array($u['role'])) {
                    $role = isset($u['role']['name']) ? (string) $u['role']['name'] : json_encode($u['role']);
                } else {
                    $role = (string) $u['role'];
                }
            } elseif (isset($u['role_id']) && $u['role_id']) {
                if (is_array($u['role_id'])) {
                    $role = json_encode($u['role_id']);
                } else {
                    $role = 'role_' . (string) $u['role_id'];
                }
            }
            if ($role === null) {
                $role = 'unknown';
            }
            if (is_string($role)) {
                $trim = trim($role);
                if (($trim !== '' && ($trim[0] === '{' || $trim[0] === '['))) {
                    $decoded = json_decode($trim, true);
                    if (is_array($decoded)) {
                        if (isset($decoded['libelle'])) {
                            $role = (string) $decoded['libelle'];
                        } elseif (isset($decoded['label'])) {
                            $role = (string) $decoded['label'];
                        } elseif (isset($decoded['name'])) {
                            $role = (string) $decoded['name'];
                        } elseif (isset($decoded['titre'])) {
                            $role = (string) $decoded['titre'];
                        } else {
                            $role = json_encode($decoded);
                        }
                    }
                }
                if (is_string($role) && preg_match('/ROLE_([A-Z_]+)/', $role, $m)) {
                    $k = $m[1];
                    $map = [
                        'USER' => 'Utilisateur',
                        'ADMIN' => 'Administrateur',
                        'SUPER_ADMIN' => 'Super-admin',
                    ];
                    if (isset($map[$k])) {
                        $role = $map[$k];
                    } else {
                        $role = ucfirst(strtolower(str_replace('_', ' ', $k)));
                    }
                }
            }
            if (!isset($roles[$role])) {
                $roles[$role] = 0;
            }
            $roles[$role]++;

            $ageVal = null;
            foreach (['age', 'age_min', 'age_max'] as $k) {
                if (isset($u[$k]) && is_numeric($u[$k])) {
                    $ageVal = (int) $u[$k];
                    break;
                }
            }
            if ($ageVal !== null) {
                $ages[] = $ageVal;
            }

            foreach (['date_creation', 'createdAt', 'created_at', 'dateCreated', 'date_creation'] as $k) {
                if (isset($u[$k]) && $u[$k]) {
                    $d = $u[$k];
                    try {
                        $dt = new \DateTime($d);
                        $key = $dt->format('Y-m');
                        if (!isset($registrations[$key])) {
                            $registrations[$key] = 0;
                        }
                        $registrations[$key]++;
                    } catch (\Throwable $e) {
                    }
                    break;
                }
            }
        }

        sort($ages);
        $avgAge = count($ages) ? array_sum($ages) / count($ages) : null;

        ksort($registrations);

        return [
            'total' => $total,
            'roles' => $roles,
            'ages' => [
                'values' => $ages,
                'min' => count($ages) ? min($ages) : null,
                'max' => count($ages) ? max($ages) : null,
                'avg' => $avgAge,
            ],
            'registrations' => $registrations,
        ];
    }

    #[Route('/admin/user/{id}/assign-exercice', name: 'app_admin_user_assign_exercice', methods: ['POST'])]
    public function assignExerciceToUser(int $id, Request $request, HttpClientInterface $httpClient): RedirectResponse
    {
        $token = $request->getSession()->get('auth_token');
        $rawExercice = (string) $request->request->get('exercice_id');
        $exerciceId = null;

        if (is_numeric($rawExercice)) {
            $exerciceId = (int) $rawExercice;
        } elseif (preg_match('~/(\d+)$~', $rawExercice, $matches) === 1) {
            $exerciceId = (int) $matches[1];
        }

        if (($exerciceId === null || $exerciceId <= 0) || !$token) {
            return $this->redirectToRoute('app_admin_users');
        }

        try {
            $options = [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'timeout' => 5,
                'json' => [
                    'utilisateur' => rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $id,
                    'utilisateur_id' => $id,
                ],
            ];
            $httpClient->request('PUT', rtrim($this->getParameter('backend_api_base'), '/') . '/exercices/' . $exerciceId, $options);
        } catch (\Throwable $e) {
        }

        return $this->redirectToRoute('app_admin_users');
    }

    #[Route('/admin/user/{id}/delete', name: 'app_admin_user_delete', methods: ['POST'])]
    public function deleteUser(int $id, Request $request, HttpClientInterface $httpClient): RedirectResponse
    {
        $token = $request->getSession()->get('auth_token');
        $confirmPhrase = (string) $request->request->get('confirm_phrase');
        $confirmUserId = (int) $request->request->get('confirm_user_id');
        $csrfToken = (string) $request->request->get('_token');

        if (!$this->isCsrfTokenValid('delete_user_' . $id, $csrfToken)) {
            return $this->redirectToRoute('app_admin_users');
        }

        if ($confirmPhrase !== 'SUPPRIMER' || $confirmUserId !== $id || !$token) {
            return $this->redirectToRoute('app_admin_users');
        }

        try {
            $httpClient->request('DELETE', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $id, [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'timeout' => 5,
            ]);
        } catch (\Throwable $e) {
            error_log('[dashboard] delete user failed: ' . $e->getMessage());
        }

        return $this->redirectToRoute('app_admin_users');
    }

    #[Route('/admin/user/{id}/edit', name: 'app_admin_user_edit', methods: ['GET', 'POST'])]
    public function editUser(int $id, Request $request, HttpClientInterface $httpClient): Response
    {
        $error = null;
        try {
            if ($request->isMethod('POST')) {
                $data = [
                    'nom' => $request->request->get('nom'),
                    'prenom' => $request->request->get('prenom'),
                    'telephone' => $request->request->get('telephone'),
                    'email' => $request->request->get('email'),
                    'pseudo' => $request->request->get('pseudo'),
                ];

                $token = $request->getSession()->get('auth_token');
                $options = ['json' => $data, 'timeout' => 5];
                if ($token) {
                    $options['headers'] = ['Authorization' => 'Bearer ' . $token];
                }

                $response = $httpClient->request('PUT', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $id, $options);

                if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                    return $this->redirectToRoute('app_admin_users');
                }

                $error = $response->getContent(false);
            }

            $token = $request->getSession()->get('auth_token');
            $options = ['timeout' => 5];
            if ($token) {
                $options['headers'] = ['Authorization' => 'Bearer ' . $token];
            }

            $response = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $id, $options);
            $user = [];
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $user = $response->toArray();
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $user = [];
        }

        return $this->render('dashboard/user_edit.html.twig', [
            'user' => $user,
            'error' => $error,
        ]);
    }

    #[Route('/admin/moduleok', name: 'app_admin_moduleok', methods: ['GET', 'POST'])]
    public function moduleOk(Request $request, HttpClientInterface $httpClient): Response
    {
        $error = null;

        if ($request->isMethod('POST')) {
            $titre = trim((string) $request->request->get('titre'));
            $description = trim((string) $request->request->get('description'));
            $lien = trim((string) $request->request->get('lien'));
            $type = trim((string) $request->request->get('type'));
            $imagePath = null;
            $imageFile = $request->files->get('image');

            if ($titre === '' || $description === '' || $lien === '' || $type === '') {
                $error = 'Tous les champs obligatoires doivent être remplis.';
            } else {
                try {
                    if ($imageFile instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
                        if (!$imageFile->isValid()) {
                            throw new \RuntimeException('Le fichier image envoyé est invalide.');
                        }

                        $uploadDir = $this->getParameter('kernel.project_dir') . '/public/uploads/ressources';
                        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                            throw new \RuntimeException('Impossible de créer le dossier d\'upload des ressources.');
                        }

                        $extension = $imageFile->guessExtension() ?: $imageFile->getClientOriginalExtension() ?: 'bin';
                        $fileName = bin2hex(random_bytes(8)) . '.' . $extension;
                        $imageFile->move($uploadDir, $fileName);
                        $imagePath = '/uploads/ressources/' . $fileName;
                    }

                    $payload = [
                        'titre' => $titre,
                        'description' => $description,
                        'lien' => $lien,
                        'type' => $type,
                    ];

                    if ($imagePath !== null) {
                        $payload['image'] = $imagePath;
                    }

                    $token = $request->getSession()->get('auth_token');
                    $options = [
                        'timeout' => 5,
                        'json' => $payload,
                    ];

                    if ($token) {
                        $options['headers'] = ['Authorization' => 'Bearer ' . $token];
                    }

                    $response = $httpClient->request('POST', rtrim($this->getParameter('backend_api_base'), '/') . '/ressources', $options);

                    if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                        $this->addFlash('success', 'La ressource a bien été créée.');
                        return $this->redirectToRoute('app_admin_moduleok');
                    }

                    $error = $response->getContent(false);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }

        return $this->render('dashboard/moduleok.html.twig', [
            'error' => $error,
            'form_data' => [
                'titre' => $request->request->get('titre', ''),
                'description' => $request->request->get('description', ''),
                'lien' => $request->request->get('lien', ''),
                'type' => $request->request->get('type', ''),
            ],
        ]);
    }

    #[\Symfony\Component\Routing\Annotation\Route('/admin/stats', name: 'app_admin_stats', methods: ['GET'])]
    public function adminStats(Request $request, HttpClientInterface $httpClient): Response
    {
        $users = [];
        $lastError = null;
        $token = $request->getSession()->get('auth_token');
        $options = ['timeout' => 5];
        if ($token) {
            $options['headers'] = ['Authorization' => 'Bearer ' . $token];
        }

        try {
            $response = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs', $options);
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $users = $this->extractCollection($response->toArray());
            } else {
                try {
                    $content = (string) $response->getContent(false);
                } catch (\Throwable $e) {
                    $content = '[non-readable response]';
                }
                $lastError = sprintf('[users] HTTP %d: %s', $response->getStatusCode(), $content);
            }
        } catch (\Throwable $e) {
            $lastError = $e->getMessage();
        }

        $userStats = $this->computeUserStats($users);

        return $this->render('dashboard/stats.html.twig', [
            'user_stats' => $userStats,
            'fetch_error' => $lastError,
        ]);
    }

    #[Route('/admin/exercice', name: 'app_admin_exercice', methods: ['GET', 'POST'])]
    public function exercice(Request $request, HttpClientInterface $httpClient): Response
    {
        $token = $request->getSession()->get('auth_token');

        if ($request->isMethod('POST')) {
            $title = $request->request->get('title');
            $description = $request->request->get('description');
            $age = $request->request->get('age');
            $ageMin = $request->request->get('age_min');
            $ageMax = $request->request->get('age_max');
            if ($description === null || $description === '') {
                $description = $request->request->get('content');
            }
            $inspiration = $request->request->get('inspiration_seconde');
            $respiration = $request->request->get('respiration_seconde');
            $utilisateurId = $this->extractUserIdFromJWT((string) $token);

            try {
                $payload = [
                    'titre' => $title,
                    'description' => $description,
                    'content' => $description,
                ];
                if ($age !== null && is_numeric($age)) {
                    $payload['age'] = (int) $age;
                }
                if ($ageMin !== null && is_numeric($ageMin)) {
                    $payload['age_min'] = (int) $ageMin;
                }
                if ($ageMax !== null && is_numeric($ageMax)) {
                    $payload['age_max'] = (int) $ageMax;
                }
                if ($inspiration !== null) {
                    $payload['inspiration_seconde'] = (int) $inspiration;
                    $payload['inspirationSeconde'] = (int) $inspiration;
                }
                if ($respiration !== null) {
                    $payload['respiration_seconde'] = (int) $respiration;
                    $payload['respirationSeconde'] = (int) $respiration;
                }
                if ($utilisateurId !== null) {
                    $payload['utilisateur'] = rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs/' . $utilisateurId;
                    $payload['utilisateur_id'] = $utilisateurId;
                }

                $options = ['json' => $payload, 'timeout' => 5];
                if ($token) {
                    $options['headers'] = ['Authorization' => 'Bearer ' . $token];
                }

                $response = $httpClient->request('POST', rtrim($this->getParameter('backend_api_base'), '/') . '/exercices', $options);
                if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                    return $this->redirectToRoute('app_admin_exercice');
                }
            } catch (\Throwable $e) {
            }
        }

        return $this->render('dashboard/exercice.html.twig');
    }

    private function extractUserIdFromJWT(string $token): ?int
    {
        if ($token === '') {
            return null;
        }

        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }

            $payload = $parts[1];
            $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
            $decoded = json_decode((string) base64_decode($payload), true);

            if (!is_array($decoded)) {
                return null;
            }

            foreach (['id', 'user_id', 'utilisateur_id'] as $key) {
                if (isset($decoded[$key]) && is_numeric($decoded[$key])) {
                    return (int) $decoded[$key];
                }
            }

            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function decodeJwtPayload(string $token): array
    {
        if ($token === '') {
            return [];
        }

        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return [];
            }

            $payload = $parts[1];
            $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
            $decoded = json_decode((string) base64_decode($payload), true);

            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function findUserFromCollection(HttpClientInterface $httpClient, ?string $token, array $identityHints): array
    {
        try {
            $options = ['timeout' => 5];
            if ($token) {
                $options['headers'] = ['Authorization' => 'Bearer ' . $token];
            }

            $response = $httpClient->request('GET', rtrim($this->getParameter('backend_api_base'), '/') . '/utilisateurs', $options);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                return [];
            }

            $users = $this->extractCollection($response->toArray());
            foreach ($users as $candidate) {
                if (!is_array($candidate)) {
                    continue;
                }

                foreach ($identityHints as $hint) {
                    $hint = trim((string) $hint);
                    if ($hint === '') {
                        continue;
                    }

                    foreach (['email', 'pseudo', 'username', 'user_identifier'] as $key) {
                        if (isset($candidate[$key]) && is_string($candidate[$key]) && strcasecmp($candidate[$key], $hint) === 0) {
                            return $candidate;
                        }
                    }
                }
            }

            return [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function extractCollection(array $data): array
    {
        if (isset($data['hydra:member']) && is_array($data['hydra:member'])) {
            return $data['hydra:member'];
        }
        if (isset($data['items']) && is_array($data['items'])) {
            return $data['items'];
        }
        if (isset($data['data']) && is_array($data['data'])) {
            return $data['data'];
        }
        if (array_values($data) === $data) {
            return $data;
        }

        foreach ($data as $value) {
            if (is_array($value) && array_values($value) === $value) {
                return $value;
            }
        }

        return [];
    }

    private function normalizeExerciceList(array $items): array
    {
        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $id = null;
            if (isset($item['id']) && is_numeric($item['id'])) {
                $id = (int) $item['id'];
            } elseif (isset($item['@id']) && is_string($item['@id']) && preg_match('~/(\d+)$~', $item['@id'], $matches) === 1) {
                $id = (int) $matches[1];
            }

            if ($id === null || isset($seen[$id])) {
                continue;
            }

            $title = (string) ($item['titre'] ?? $item['title'] ?? $item['nom'] ?? ('Exercice #' . $id));
            $normalized[] = [
                'id' => $id,
                'titre' => $title,
            ];
            $seen[$id] = true;
        }

        return $normalized;
    }

    private function normalizeRessourceList(array $items): array
    {
        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $id = null;
            if (isset($item['id']) && is_numeric($item['id'])) {
                $id = (int) $item['id'];
            } elseif (isset($item['@id']) && is_string($item['@id']) && preg_match('~/([0-9]+)$~', $item['@id'], $matches) === 1) {
                $id = (int) $matches[1];
            }

            if ($id === null || isset($seen[$id])) {
                continue;
            }

            $normalized[] = [
                'id' => $id,
                'titre' => (string) ($item['titre'] ?? $item['title'] ?? $item['nom'] ?? $item['label'] ?? ('Ressource #' . $id)),
                'description' => (string) ($item['description'] ?? $item['contenu'] ?? $item['content'] ?? ''),
                'image' => (string) ($item['image'] ?? $item['imagePath'] ?? $item['image_url'] ?? $item['urlImage'] ?? ''),
                'lien' => (string) ($item['lien'] ?? $item['url'] ?? $item['link'] ?? ''),
                'type' => (string) ($item['type'] ?? $item['category'] ?? 'ressource'),
            ];
            $seen[$id] = true;
        }

        return $normalized;
    }
}
