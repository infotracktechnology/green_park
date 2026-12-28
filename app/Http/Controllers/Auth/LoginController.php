<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Student;
use illuminate\Database\Eloquent\Model;
use App\Providers\UserLogServiceProvider;
use App\Models\UserSession;

class LoginController extends Controller
{

    public function login(Request $request)
    {

        if (Auth::guard('web')->attempt(['username' => $request->username, 'password' => $request->password])) {
            $user = Auth::guard('web')->user();
            UserLogServiceProvider::storelog($user->id, $user->type, 'login successful', 'Web');
            return redirect()->route('admin.home')->with('success', 'Welcome back!');
        } 

        elseif ($student = Student::where('user_name', $request->username)->where('password', $request->password)->first()) {
            Auth::guard('student')->login($student);
            $request->session()->regenerate();

            $autoLoggedOut = UserSession::registerSession((string) $student->student_id,'Student','web',session()->getId(),$request->userAgent(),$request->ip());

            $msg = $autoLoggedOut
                ? 'Welcome back! Your previous web session has been automatically logged out.'
                : 'Welcome back!';

            UserLogServiceProvider::storelog($student->student_id, 'Student', 'login successful', 'Web');
            return redirect()->route('studentdashboard')->with('success', $msg);
        }

        return redirect()->back()->with('error', 'Invalid username or password.');
    }

    function showLoginForm()
    {
        if (Auth::guard('web')->check()) {
            return redirect()->route('admin.home');
        } elseif (Auth::guard('student')->check()) {
            return redirect()->route('studentdashboard');
        }

        return view('auth.login');
    }
}
