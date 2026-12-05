<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request, ActivityLogger $logger)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (! Auth::attempt($request->only('email', 'password'))) {
            $logger->log(
                module: 'auth',
                action: 'login_failed',
                description: "Percobaan login gagal untuk {$request->email}",
                subjectLabel: (string) $request->email,
                properties: ['attempted_email' => (string) $request->email],
            );

            throw ValidationException::withMessages([
                'email' => [__('admin.auth_invalid_credentials')],
            ]);
        }

        $user = Auth::user();
        $token = $user->createToken('auth')->plainTextToken;

        $logger->log(
            module: 'auth',
            action: 'login',
            description: "{$user->name} berhasil login ke sistem",
            subject: $user,
            subjectLabel: $user->email,
            actor: $user,
        );

        return response()->json([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    public function logout(Request $request, ActivityLogger $logger)
    {
        $user = $request->user();
        $logger->log(
            module: 'auth',
            action: 'logout',
            description: "{$user->name} logout dari sistem",
            subject: $user,
            subjectLabel: $user->email,
            actor: $user,
        );

        $user->currentAccessToken()->delete();

        return response()->json(['message' => __('admin.auth_logged_out')]);
    }

    public function user(Request $request)
    {
        return response()->json([
            'user' => [
                'id' => $request->user()->id,
                'name' => $request->user()->name,
                'email' => $request->user()->email,
            ],
        ]);
    }

    public function updatePassword(Request $request, ActivityLogger $logger)
    {
        $request->validate([
            'current_password' => ['required'],
            'new_password' => ['required', 'string', 'min:6'],
        ]);

        $user = $request->user();

        if (! \Illuminate\Support\Facades\Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => [__('admin.auth_current_password_mismatch')],
            ]);
        }

        $user->password = \Illuminate\Support\Facades\Hash::make($request->new_password);
        $user->save();

        $logger->log(
            module: 'auth',
            action: 'password_changed',
            description: "{$user->name} mengubah password akun",
            subject: $user,
            subjectLabel: $user->email,
            actor: $user,
        );

        return response()->json(['message' => __('admin.auth_password_updated')]);
    }
}
