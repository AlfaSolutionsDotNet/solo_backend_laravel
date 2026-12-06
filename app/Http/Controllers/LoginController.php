<?php

namespace App\Http\Controllers;
use App\Models\Admin;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;

class LoginController extends Controller
{

    function login()
    {
        $setting = Setting::first();
        if ($setting) {
            Session::put('app_name', $setting->app_name);
        }
        if (Session::get('user_name')) {
            return redirect('/index');
        }
        return view('login');
    }

    public function checklogin(Request $request)
    {
        $data = $request->validate([
            'user_name' => 'required|string',
            'user_password' => 'required|string|max:1024',
        ]);
        $admin = Admin::where('user_name', $data['user_name'])->first();
        if (!$admin || !$admin->passwordMatches($data['user_password'])) {
            return back()->with('message', 'Wrong credentials !');
        }

        if (Hash::needsRehash($admin->user_password)) {
            $admin->setPassword($data['user_password']);
            $admin->save();
        }

        $request->session()->regenerate();
        $request->session()->put([
            'user_name' => $admin->user_name,
            'user_type' => $admin->user_type,
        ]);

        return redirect()->route('index');
    }

    public function logout(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect(url('/'));
    }
}
