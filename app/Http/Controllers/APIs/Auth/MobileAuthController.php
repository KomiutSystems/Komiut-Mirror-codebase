<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Auth;

use App\Auth\Roles;
use App\Enums\UserType;
use App\Http\Controllers\APIs\AuthController;
use App\Http\Controllers\Controller;
use App\Models\Crew;
use App\Models\User;
use App\Models\VehicleUser;
use App\Services\Auth\HeldRefusal;
use App\Services\Auth\LoginRefusals;
use App\Services\Super\Access\AccessChangeRecorder;
use App\Services\Sql\PlateSql;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * @group Auth
 *
 * The mobile app's one sign-in form for everyone who is not a passenger:
 * a phone number, and EITHER the bus's number plate OR a password.
 *
 *   plate     the bus crew (driver, conductor) -- exactly driver/login, but
 *             the session can only reach crew screens: a plate is painted on
 *             the bus, so the session is that bus's crew only (CrewSession).
 *   password  stage managers (Queue Supervisor) and investors -- the same
 *             account and password as the web, through AuthController::login.
 *             Crew may type their password too: they get the same crew
 *             session as the plate, on the bus they are assigned to.
 *
 * Other SACCO staff (admin, finance...) use the web dashboard: the app has no
 * screens for them, so no session is issued.
 *
 * The plate is tried first, and only when the second field looks like a plate
 * and the phone belongs to a crew account; anything else is a password. Every
 * failure answers the same way, so the form never says which half was wrong.
 */
class MobileAuthController extends Controller
{
    /**
     * Roles that have screens in the mobile app, and the key the app routes on.
     * An account with none of these (a passenger, a support agent) is refused
     * here with a pointer to the right sign-in.
     */
    public const MOBILE_STAFF_ROLES = [
        Roles::QUEUE_SUPERVISOR => 'stage_manager',
        Roles::INVESTOR => 'investor',
    ];

    private const FAILED = "We couldn't sign you in. Check your phone number and your number plate or password, then try again.";

    /**
     * Sign in with phone + plate (crew) or phone + password (staff, investors)
     *
     * @unauthenticated
     *
     * @bodyParam phone string required The account's phone number, any form (07…, 254…, +254…). Example: 0712345678
     * @bodyParam secret string required The bus's number plate (crew) or the account password (staff). Example: KDA 123A
     * @bodyParam firebase_token string Push token, as on the other sign-ins.
     * @bodyParam device_id string Device id, as on the other sign-ins.
     *
     * @response 200 {"session": "crew", "...": "driver/login's body"}
     * @response 200 {"session": "staff", "staff_roles": ["stage_manager"], "...": "login's body: access_token, refresh_token, user, permissions, sacco"}
     */
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|max:20',
            'secret' => 'required|string|max:255',
        ], [
            'phone.required' => 'Enter your phone number.',
            'secret.required' => 'Enter your number plate or your password.',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }

        $phone = trim((string) $request->input('phone'));
        $secret = (string) $request->input('secret');
        $fallback = null;
        $forms = Phone::lookupForms($phone);

        // driver/login matches the phone exactly as stored, so hand it the
        // stored form: here the crew may type 07…, 254… or +254….
        $crewPhone = $forms === [] || ! $this->looksLikePlate($secret) ? null
            : User::whereIn('phone', $forms)->where('type', UserType::Driver->value)->value('phone');
        if ($crewPhone !== null) {
            $held = new HeldRefusal;
            $crew = $this->asCrew($request, (string) $crewPhone, $secret, $held);
            if ($crew->getStatusCode() === 200) {
                return $crew;
            }
            // A crew member whose password happens to look like a plate still
            // gets the password check below, before the failure is reported.
            $fallback = $crew;
        }

        [$user, $isCrew] = $this->byPassword($forms, $secret);
        if ($user === null) {
            // Counted like a failed web sign-in, so guessing a staff password
            // here trips the same per-account alarm.
            app(AccessChangeRecorder::class)->recordFailedLogin($phone, (string) $request->ip());

            // A crew attempt that failed held its reason back while the
            // password could still succeed; both have failed now, so it is the
            // reason. Otherwise it was a password, against an account or none.
            if ($fallback !== null) {
                $held->releaseTo(app(LoginRefusals::class));
            } else {
                $known = $forms !== [] ? User::whereIn('phone', $forms)->first(['id', 'status', 'password']) : null;
                $reason = match (true) {
                    $known === null => LoginRefusals::UNKNOWN_PHONE,
                    ! $known->status => LoginRefusals::INACTIVE_ACCOUNT,
                    ! filled($known->password) => LoginRefusals::NO_PASSWORD,
                    default => LoginRefusals::WRONG_PASSWORD,
                };
                app(LoginRefusals::class)->record('mobile', $reason, $phone, $request->ip(), [
                    'user_id' => $known === null ? null : (int) $known->id,
                    // A plate-shaped entry from a phone that is not crew: a
                    // driver nobody has registered, typing the bus's plate.
                    'entered_a_plate' => $this->looksLikePlate($secret),
                ]);
            }

            return $fallback ?? response()->json(['error' => self::FAILED, 'message' => self::FAILED], 401);
        }

        $staffRoles = array_values(array_intersect_key(self::MOBILE_STAFF_ROLES, array_flip($user->getRoleNames()->all())));
        if ($staffRoles !== []) {
            return $this->asStaff($request, (string) $user->phone, $secret, $staffRoles);
        }

        // A crew member's password opens the same crew session as their
        // plate, on the bus they are assigned to -- the password says who they
        // are, not which bus, and only the plate sign-in moves them to another.
        if ($isCrew) {
            // Either brand's bus: the sign-in is unauthenticated, so the
            // app's brand would otherwise hide the other brand's assignment.
            $bus = VehicleUser::with(['vehicle' => fn ($q) => $q->withoutGlobalScope(\App\Models\Scopes\BrandScope::class)->select('id', 'plate')])->where('user_id', $user->id)
                ->where('status', true)->whereNull('end_date')->latest('id')->first()?->vehicle;
            if ($bus === null || ! filled($bus->plate)) {
                app(LoginRefusals::class)->record('mobile', LoginRefusals::NO_ASSIGNMENT, $phone, $request->ip(), ['user_id' => (int) $user->id]);

                return response()->json([
                    'error' => 'You have no bus assigned. Sign in with the number plate of the bus you are on.',
                    'reason' => 'no_assignment',
                ], 403);
            }

            return $this->tag($this->asCrew($request, (string) $user->phone, (string) $bus->plate), ['signed_in_with' => 'password']);
        }

        app(LoginRefusals::class)->record('mobile', LoginRefusals::NO_MOBILE_ROLE, $phone, $request->ip(), ['user_id' => (int) $user->id]);

        return response()->json([
            'error' => 'This account has no screens in the app. Passengers sign in with Google or Apple; SACCO staff use the Komiut dashboard on the web.',
            'reason' => 'no_mobile_role',
        ], 403);
    }

    /**
     * The account this password belongs to, and whether it is crew. Crew
     * passwords live on their Crew row (the older app's phone + password
     * sign-in, AuthController::login); everyone else's on the user.
     *
     * @param  list<string>  $forms
     * @return array{0: ?User, 1: bool}
     */
    private function byPassword(array $forms, string $secret): array
    {
        if ($forms === []) {
            return [null, false];
        }

        $crew = Crew::whereIn('phone', $forms)->where('status', true)->get()
            ->first(fn (Crew $c) => filled($c->password) && Hash::check($secret, (string) $c->password));
        if ($crew !== null && $crew->user_id !== null) {
            $user = User::find($crew->user_id);
            if ($user !== null && $user->status) {
                return [$user, true];
            }
        }

        $user = User::whereIn('phone', $forms)->first();
        if ($user === null || ! $user->status || ! filled($user->password) || ! Hash::check($secret, (string) $user->password)) {
            return [null, false];
        }

        return [$user, $user->type === UserType::Driver];
    }

    private function looksLikePlate(string $secret): bool
    {
        return preg_match('/^[A-Z]{2,4}\d{1,4}[A-Z]{0,2}$/', PlateSql::normalise($secret)) === 1;
    }

    /**
     * driver/login, with a session limited to crew screens. With $held, a
     * refusal is handed back rather than written down: the caller still has
     * the password to try.
     */
    private function asCrew(Request $request, string $phone, string $plate, ?HeldRefusal $held = null): JsonResponse
    {
        $sub = Request::create($request->getRequestUri(), 'POST', ['phone' => $phone, 'plate' => $plate], [], [], $this->origin($request));
        $sub->attributes->set('token_abilities', ['crew']);
        if ($held !== null) {
            $sub->attributes->set('refusal_sink', $held);
        }

        /** @var JsonResponse $res */
        $res = app()->call([app(DriverAuthController::class), 'login'], ['request' => $sub]);

        return $res->getStatusCode() === 200 ? $this->tag($res, ['session' => 'crew']) : $res;
    }

    /** AuthController::login: the same account and password as the web. */
    private function asStaff(Request $request, string $phone, string $password, array $staffRoles): JsonResponse
    {
        $sub = Request::create($request->getRequestUri(), 'POST', array_filter([
            'phone' => $phone,
            'password' => $password,
            'firebase_token' => $request->input('firebase_token'),
            'device_id' => $request->input('device_id'),
        ], fn ($v) => $v !== null), [], [], $this->origin($request));

        // AuthController checks the password with Auth::attempt on the default
        // guard. Pin it to the password guard for the call, whatever an
        // earlier step in this process switched it to, then put it back.
        $guard = Auth::getDefaultDriver();
        Auth::shouldUse('web');
        try {
            /** @var JsonResponse $res */
            $res = app(AuthController::class)->login($sub);
        } finally {
            Auth::shouldUse($guard);
        }

        return $res->getStatusCode() === 200 ? $this->tag($res, ['session' => 'staff', 'staff_roles' => $staffRoles]) : $res;
    }

    /**
     * Who is signing in, for the inner request: their address (throttling,
     * the login-burst alert, the access log) and app. NOT the original's
     * headers wholesale -- its JSON content type would make the inner request
     * read an empty JSON body instead of the fields set here.
     *
     * @return array<string, string>
     */
    private function origin(Request $request): array
    {
        return array_filter([
            'REMOTE_ADDR' => (string) $request->ip(),
            'HTTP_USER_AGENT' => (string) $request->userAgent(),
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function tag(JsonResponse $res, array $extra): JsonResponse
    {
        return $res->getStatusCode() === 200 ? $res->setData($extra + (array) $res->getData(true)) : $res;
    }
}
