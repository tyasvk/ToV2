<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Menentukan data yang dibagikan secara default ke semua halaman.
     */
    public function share(Request $request): array
    {
        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'balance' => $request->user()->balance,
                    'participant_number' => $request->user()->participant_number,
                    'agency_name' => $request->user()->agency_name,
                    'membership_expires_at' => $request->user()->membership_expires_at,
                    'avatar' => $request->user()->avatar,
                    'province_code' => $request->user()->province_code,
                    'gender' => $request->user()->gender,
                    'instance_type' => $request->user()->instance_type,
                    'created_at' => $request->user()->created_at,
                    'roles' => $request->user()->getRoleNames(),
                ] : null,
            ],
            'flash' => [
                'message'      => fn () => $request->session()->get('message'),
                'success'      => fn () => $request->session()->get('success'),
                'error'        => fn () => $request->session()->get('error'),
                'snapToken'    => fn () => $request->session()->get('snapToken'),
                'tryout_popup' => fn () => $request->session()->get('tryout_popup'),
            ],
        ]);
    }
}