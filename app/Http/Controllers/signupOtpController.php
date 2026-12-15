<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\SignupOtp;
use Carbon\Carbon;
use Mail;

class signupOtpController extends Controller
{
    /**
     * BOTH ACTIONS ARE SHUT (COM-009). These two routes are public (no token) and mail a four-digit code to any address a stranger types, behind only the global
     * mail switch: a public mail relay. They have been dead only by accident: `App\Models\SignupOtp` below does not exist (its file was deleted on 19 Jun 2026), so
     * both answered 500 and nobody noticed, and the front end never calls them. Creating the model would have switched the relay ON, so the answer is a plain 410
     * instead, given before anything else happens (no validation, no database, no cache, no mail).
     *
     * Everything below each `return` is unreachable on purpose and left in place for the cleanup that removes this controller and its two routes.
     */
    private const SWITCHED_OFF = 'Signing up with an e-mailed code has been switched off.';

   // Send OTP
    public function sendOtp(Request $request)
    {
        return response()->json(['status' => false, 'message' => self::SWITCHED_OFF], 410);

        // UNREACHABLE: see the note above the class body. Kept for the cleanup, not for use.
        $request->validate([
            'email' => 'required|email'
        ]);

        $email = $request->email;

        $otp = rand(1000,9999);

        SignupOtp::updateOrCreate(
            ['email' => $email],
            [
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(10),
                'is_verified' => false
            ]
        );

        // THE GATE. This is the ONLY anonymous send path in the codebase - the
        // pre-authentication signup flow, which cannot hold a token by nature. It
        // sends a fixed four-digit OTP to one address, so the blast radius is
        // small, but it consulted the flag zero times and "email is off" was
        // believed to cover it.
        if (!\App\Support\MailGate::allowed()) {
            return response()->json(['status' => false, 'message' => \App\Support\MailGate::reason()], 503);
        }

        // Send email
        Mail::raw("Your OTP is: $otp", function ($message) use ($email) {
            $message->to($email)
                    ->subject('Your OTP Code');
        });

        return response()->json([
            'status' => true,
            'message' => 'OTP sent successfully'
        ]);
    }

    // Verify OTP
    public function verifyOtp(Request $request)
    {
        return response()->json(['status' => false, 'message' => self::SWITCHED_OFF], 410);

        // UNREACHABLE: see the note above the class body. Kept for the cleanup, not for use.
        $request->validate([
            'email' => 'required|email',
            'otp' => 'required'
        ]);

        $record = SignupOtp::where('email', $request->email)
                    ->where('otp', $request->otp)
                    ->first();

        if(!$record){
            return response()->json([
                'status' => false,
                'message' => 'Invalid OTP'
            ]);
        }

        if(Carbon::now()->gt($record->expires_at)){
            return response()->json([
                'status' => false,
                'message' => 'OTP expired'
            ]);
        }

        $record->update([
            'is_verified' => true
        ]);

        return response()->json([
            'status' => true,
            'message' => 'OTP verified successfully'
        ]);
    }
}
