<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda\Onboarding;

use App\Enums\Boda\ApplicationStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\BodaApplicant;
use App\Models\Boda\BodaApplication;
use App\Services\Boda\Onboarding\ApplicationFlags;
use App\Services\Boda\Onboarding\Applications;
use App\Services\Boda\Onboarding\ApplicationView;
use App\Services\Boda\Onboarding\Declarations;
use App\Services\Boda\Onboarding\PhotoRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — rider onboarding
 *
 * The applicant's own application, behind a `bap_` applicant token from
 * POST boda/otp/verify (not a sign-in token). Never an image URL or ID number.
 */
class ApplicationController extends Controller
{
    public function __construct(
        private readonly Applications $applications,
        private readonly ApplicationFlags $flags,
        private readonly Declarations $declarations,
    ) {}

    /**
     * My application
     *
     * Items come in the order face, plate, bike, id_front, licence, insurance;
     * `reason` only on a `fix` item, in the Accept-Language language (sw or en).
     *
     * @response 200 {"application": {"id": "9f0c...", "status": "draft", "phone": "0712345678", "plate": null, "colour": null, "items": [{"key": "face", "state": "missing"}, {"key": "plate", "state": "fix", "reason": "The plate is not readable."}], "ready_to_ride": false}}
     */
    public function show(Request $request): JsonResponse
    {
        return $this->respond($request, $this->application($request));
    }

    /**
     * Set plate and colour
     *
     * Draft or needs_fix only.
     *
     * @bodyParam plate string required Example: KMFA 123A
     * @bodyParam colour string required black, red, blue, white, silver or green. Example: red
     *
     * @response 409 {"error": "Your application can't be changed now.", "reason": "not_editable"}
     */
    public function update(Request $request): JsonResponse
    {
        $plate = BodaApplication::displayPlate(is_string($request->input('plate')) ? $request->input('plate') : null);
        $colour = $request->input('colour');
        $errors = [];
        if ($plate === null) {
            $errors['plate'] = ['Enter the plate as on the bike, for example KMFA 123A.'];
        }
        if (! is_string($colour) || ! in_array($colour, BodaApplication::COLOURS, true)) {
            $errors['colour'] = ['Choose one of: '.implode(', ', BodaApplication::COLOURS).'.'];
        }
        if ($errors !== []) {
            return response()->json(['errors' => $errors], 400);
        }

        $id = $this->application($request)->id;
        $refused = DB::transaction(function () use ($id, $plate, $colour): ?JsonResponse {
            $application = BodaApplication::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! $this->applications->plateEditable($application)) {
                return $this->notEditable();
            }
            $this->applications->setPlateAndColour($application, $plate, $colour);

            return null;
        });

        return $refused ?? $this->respond($request, BodaApplication::findOrFail($id));
    }

    /**
     * Upload a photo
     *
     * Multipart field `photo`, JPEG or PNG, at most 7 MB. kind: face, bike,
     * id_front (draft, or needs_fix while that item needs fixing), licence,
     * insurance (any time but rejected, until verified). Replaces the previous one.
     *
     * @urlParam kind string required Example: face
     *
     * @response 422 {"error": "Send a JPEG or PNG photo.", "reason": "photo_type"}
     * @response 429 {"error": "Too many requests. Try again shortly.", "reason": "too_many_requests"}
     * @response 429 {"error": "Another photo is still uploading. Try again shortly.", "reason": "upload_busy"}
     */
    public function photo(Request $request, string $kind): JsonResponse
    {
        if (! in_array($kind, BodaApplication::PHOTO_KEYS, true)) {
            return response()->json(['error' => 'There is no such photo.', 'reason' => 'not_found'], 404);
        }
        $file = $request->file('photo');
        if (! $file instanceof UploadedFile) {
            return response()->json(['errors' => ['photo' => ['Attach the photo.']]], 400);
        }

        $application = $this->application($request);
        if (! $this->applications->photoEditable($application, $kind)) {
            return $this->notEditable();
        }
        try {
            $this->applications->attachPhoto($application, $kind, $file);
        } catch (PhotoRejected $e) {
            return $e->toResult()->toResponse();
        }

        return $this->respond($request, $application->refresh());
    }

    /**
     * Submit for review
     *
     * Needs plate, colour, face, bike and id_front, none still to fix.
     * Send an Idempotency-Key to retry safely.
     *
     * @bodyParam terms_accepted boolean Acceptance of the current rider terms. Example: true
     * @bodyParam safety_gear boolean Declaration that the rider has the required safety gear. Example: true
     *
     * @response 422 {"error": "Accept the rider terms and declare your safety gear before submitting.", "reason": "declarations_required", "missing": ["terms_accepted", "safety_gear"]}
     * @response 503 {"error": "Rider terms are unavailable. Try again later.", "reason": "terms_unavailable"}
     * @response 422 {"error": "Some things are still missing.", "reason": "incomplete", "missing": ["face", "id_front"]}
     * @response 422 {"error": "Your application is already with us.", "reason": "already_submitted"}
     */
    public function submit(Request $request): JsonResponse
    {
        $id = $this->application($request)->id;
        $declarations = $request->only(['terms_accepted', 'safety_gear']);

        $refused = DB::transaction(function () use ($id, $declarations): ?JsonResponse {
            $application = BodaApplication::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($application->status === ApplicationStatus::UnderReview) {
                return response()->json(['error' => 'Your application is already with us.', 'reason' => 'already_submitted'], 422);
            }
            if (! $application->status->applicantEditable()) {
                return $this->notEditable();
            }
            $validator = Validator::make($declarations, [
                'terms_accepted' => 'sometimes|boolean',
                'safety_gear' => 'sometimes|boolean',
            ]);
            if ($validator->fails()) {
                return response()->json(['errors' => $validator->messages()], 400);
            }
            $values = array_map(static fn ($value): bool => (bool) $value, $validator->validated());
            $refusal = $this->declarations->record($application, $values);
            if ($refusal !== null) {
                return $refusal->toResponse();
            }
            $missing = $this->applications->missingForSubmit($application);
            if ($missing !== []) {
                return response()->json(['error' => 'Some things are still missing.', 'reason' => 'incomplete', 'missing' => $missing], 422);
            }

            $application->forceFill([
                'status' => ApplicationStatus::UnderReview,
                'submitted_at' => now(),
                'last_activity_at' => now(),
            ])->save();
            $this->flags->refresh($application);

            return null;
        });

        return $refused ?? $this->respond($request, BodaApplication::findOrFail($id));
    }

    /**
     * Apply again
     *
     * Rejected: back to draft with every item to send again. A repeated reopen
     * of that draft returns its current contents without resetting them.
     *
     * @response 409 {"error": "Your application can't be changed now.", "reason": "not_editable"}
     */
    public function reopen(Request $request): JsonResponse
    {
        $id = $this->application($request)->id;

        $refused = DB::transaction(function () use ($id): ?JsonResponse {
            $application = BodaApplication::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($application->status === ApplicationStatus::Draft && (int) $application->reapply_count > 0) {
                return null;
            }
            if ($application->status !== ApplicationStatus::Rejected) {
                return $this->notEditable();
            }

            $this->applications->resetItems($application);
            $application->forceFill([
                'status' => ApplicationStatus::Draft,
                'reapply_count' => (int) $application->reapply_count + 1,
                'submitted_at' => null,
                'last_activity_at' => now(),
                // The images are gone: their documents start over too, unverified.
                'licence_number' => null,
                'licence_expires_on' => null,
                'licence_verified_at' => null,
                'insurer' => null,
                'insurance_number' => null,
                'insurance_expires_on' => null,
                'insurance_verified_at' => null,
            ])->save();

            return null;
        });

        return $refused ?? $this->respond($request, BodaApplication::findOrFail($id));
    }

    private function application(Request $request): BodaApplication
    {
        return $request->attributes->get(BodaApplicant::ATTRIBUTE);
    }

    private function respond(Request $request, BodaApplication $application): JsonResponse
    {
        return response()->json(['application' => ApplicationView::forApplicant($application, ApplicationView::localeFrom($request))]);
    }

    private function notEditable(): JsonResponse
    {
        return response()->json(['error' => "Your application can't be changed now.", 'reason' => 'not_editable'], 409);
    }
}
