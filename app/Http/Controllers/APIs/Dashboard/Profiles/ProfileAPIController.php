<?php

namespace App\Http\Controllers\APIs\Dashboard\Profiles;

use App\Http\Controllers\Controller;
use App\Models\Boda\BodaRider;
use App\Models\Crew;
use App\Models\Gender;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class ProfileAPIController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:sanctum');
    }

    public function editProfile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:0',
            'crew_id' => 'required|integer|min:0',
            'firstname' => 'required|string',
            'lastname' => 'required|string',
            'dob' => 'required_if:crew_id,=,0|date',
            // 'phone' => 'required|digits:10|unique:users,phone,' . $request->id,
            'gender' => 'required_if:crew_id,=,0|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }
        // Self-service profile edit: the target must belong to the authenticated
        // user — never trust the client-supplied id (that let anyone edit anyone
        // else's profile). Mirrors the fix already shipped in the web
        // ProfileController::editProfile.
        $isRider = false;
        if ($request->crew_id > 0) {
            $user = Crew::find($request->crew_id);
            if ($user == null || $user->user_id !== auth()->id()) {
                return response()->json(['error' => 'Invalid profile id provided!'], 401);
            }
        } else {
            $user = auth()->user();
            $phone = $request->input('phone');
            $phoneChanged = $request->exists('phone') && $phone !== $user->phone
                && (! is_scalar($phone) || Phone::normalise((string) $phone) === null
                    || Phone::normalise((string) $phone) !== Phone::normalise($user->phone));

            $isRider = BodaRider::where('user_id', $user->id)->exists();
            if ($isRider
                && (trim((string) $request->firstname) !== trim((string) $user->firstname)
                    || trim((string) $request->lastname) !== trim((string) $user->lastname)
                    || $phoneChanged)) {
                return response()->json(['error' => 'Rider identity changes require support.', 'reason' => 'rider_profile_locked'], 409);
            }

            $gender = Gender::where('name', $request->gender)->first();
            $user->dob = $request->dob;
            if ($gender != null) {
                $user->gender_id = $gender->id;
            }
        }
        if (! $isRider) {
            $user->firstname = $request->firstname;
            $user->lastname = $request->lastname;
        }

        // $user->phone = $request->phone;
        if ($user->save()) {
            return response()->json(['success' => 'Profile Update successfully!']);
        } else {
            return response()->json(['error' => 'Unable to update profile'], 401);
        }
    }

    public function changePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'current_password' => 'required|string',
            'new_password' => 'required|min:8|string|same:confirm_password',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }
        if (Hash::check($request->current_password, auth()->user()->password)) {
            // save
            $user = User::find(Auth::user()->id);
            $user->password = Hash::make($request->new_password);
            if ($user->save()) {
                return response()->json(['success' => 'Password update successfully!']);
            } else {
                return response()->json(['error' => 'Unable to update password!'], 401);
            }
        } else {
            return response()->json(['error' => 'Current Password is incorrect!'], 401);
        }
    }

    public function uploadProfilePicture(Request $request)
    {
        if (BodaRider::where('user_id', $request->user()->id)->exists()) {
            return response()->json(['error' => 'Rider photo changes require review.', 'reason' => 'rider_profile_locked'], 409);
        }

        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,png,jpg|max:2048',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }
        $imageName = Auth::user()->id.'.'.$request->image->extension();
        $user = Auth::user();
        if ($user->image != null) {
            if (file_exists(public_path('/images/profiles/'.$user->image))) {
                unlink(public_path().'/images/profiles/'.$user->image);
            }
        }
        if ($request->image->move(public_path('images/profiles'), $imageName)) {

            $user->image = $imageName;
            if ($user->save()) {
                return response()->json(['success' => 'Profile Picture updated successfully!', 'image' => $imageName]);
            } else {
                return response()->json(['error' => 'Unable to update profile picture'], 401);
            }
        } else {
            return response()->json(['error' => 'Unable to upload profile picture'], 401);
        }
    }
}
