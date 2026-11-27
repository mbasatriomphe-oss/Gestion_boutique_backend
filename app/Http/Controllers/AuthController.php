<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\vendeurs;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    /**
     * Inscription d'un nouvel utilisateur (user normal)
     */
    public function register(Request $request)
    {
        $validated = $request->validate([
            'nom' => 'required|string|max:255',
            'post_nom' => 'nullable|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::create([
            'nom' => $validated['nom'],
            'post_nom' => $validated['post_nom'] ?? null,
            'prenom' => $validated['prenom'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => 'user', // Par défaut, rôle user
        ]);

        // Créer un token Sanctum pour l'utilisateur
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Inscription réussie',
            'user' => $user,
            'token' => $token,
            'token_type' => 'Bearer'
        ], 201);
    }

    /**
     * Création d'un compte admin (à protéger ou à désactiver après usage)
     */
    public function registerAdmin(Request $request)
    {
        // Option 1: Protéger par un mot de passe secret
        $request->validate([
            'secret' => 'required|string|in:' . env('ADMIN_SECRET_KEY', 'admin123'),
        ]);

        $validated = $request->validate([
            'nom' => 'required|string|max:255',
            'post_nom' => 'nullable|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::create([
            'nom' => $validated['nom'],
            'post_nom' => $validated['post_nom'] ?? null,
            'prenom' => $validated['prenom'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role' => 'admin',
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Compte admin créé avec succès',
            'user' => $user,
            'token' => $token,
            'token_type' => 'Bearer'
        ], 201);
    }

    /**
     * Connexion
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        try {
            $user = User::where('email', $credentials['email'])->first();

            if (!$user || !Hash::check($credentials['password'], $user->getAuthPassword())) {
                $vendeur = $this->findVendeur($credentials['email'], $credentials['password']);

                if ($vendeur) {
                    return $this->vendeurLoginResponse($vendeur);
                }
                return response()->json([
                    'status' => 'error',
                    'message' => 'Email ou mot de passe incorrect'
                ], 401);
            }

            $token = $user->createToken('auth_token')->plainTextToken;

            return response()->json([
                'status' => 'success',
                'message' => 'Connexion réussie',
                'user' => [
                    'id' => $user->id,
                    'nom' => $user->nom,
                    'prenom' => $user->prenom,
                    'email' => $user->email,
                    'role' => $user->role
                ],
                'token' => $token,
                'token_type' => 'Bearer'
            ]);
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $driverCode = (int) ($exception->errorInfo[1] ?? 0);
            // Avoid logging SQL bindings, credentials or the login payload.
            Log::error('Login database failure', [
                'sqlstate' => $sqlState,
                'driver_code' => $driverCode,
                'connection' => config('database.default'),
            ]);

            if ($sqlState === '42S02' || $driverCode === 1146) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'DATABASE_SCHEMA_MISSING',
                    'message' => 'Une table nécessaire à la connexion est absente. Les migrations de la base doivent être exécutées.',
                ], 503);
            }

            return response()->json([
                'status' => 'error',
                'code' => 'DATABASE_UNAVAILABLE',
                'message' => 'Base de données momentanément indisponible.',
            ], 503);
        }
    }

    /**
     * Connexion vendeur (via table vendeurs : email + password)
     */
    public function loginVendeur(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $vendeur = $this->findVendeur($request->email, $request->password);

        if (!$vendeur) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Email ou mot de passe vendeur incorrect',
            ], 401);
        }

        return $this->vendeurLoginResponse($vendeur);
    }

    private function findVendeur(string $email, string $password): ?vendeurs
    {
        $vendeur = vendeurs::where('email', $email)->first();

        return $vendeur && Hash::check($password, $vendeur->getAuthPassword()) ? $vendeur : null;
    }

    private function vendeurLoginResponse(vendeurs $vendeur)
    {
        $token = $vendeur->createToken('vendeur_auth_token')->plainTextToken;

        return response()->json([
            'status'  => 'success',
            'message' => 'Connexion vendeur réussie',
            'user' => [
                'id'        => $vendeur->id,
                'nom'       => $vendeur->nom,
                'prenom'    => $vendeur->prenom,
                'email'     => $vendeur->email,
                'code'      => $vendeur->code,
                'telephone' => $vendeur->telephone,
                'role'      => 'vendeur',
            ],
            'token' => $token,
            'token_type' => 'Bearer',
        ]);
    }

    /**
     * Déconnexion
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Déconnexion réussie'
        ]);
    }
}
