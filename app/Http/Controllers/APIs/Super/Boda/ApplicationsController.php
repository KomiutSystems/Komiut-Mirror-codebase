<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Super\Boda;

use App\Enums\Boda\ApplicationStatus;
use App\Enums\Boda\ItemState;
use App\Http\Controllers\Concerns\PaginatesResults;
use App\Http\Controllers\Controller;
use App\Models\Boda\BodaApplication;
use App\Services\Boda\Onboarding\OnboardingResult;
use App\Services\Boda\Onboarding\StaffReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * @group Super — boda rider applications
 *
 * Staff review of rider applications: per-item verdicts, identity and
 * documents, the decision. Everything needs Review Boda; writes are throttled
 * and audited. Cross-brand; `brand` filters.
 */
class ApplicationsController extends Controller
{
    use PaginatesResults;

    private const PER_PAGE = 20;

    public function __construct(private readonly StaffReview $review) {}

    /**
     * List applications
     *
     * @authenticated
     *
     * @queryParam status string draft, under_review, needs_fix, approved or rejected. Example: under_review
     * @queryParam q string Phone (any form, matched on the last 9 digits) or plate. Example: KMFA123A
     * @queryParam brand string Only this brand. Example: komiut
     * @queryParam page integer Example: 1
     *
     * @response {"applications": [{"id": "9f0c...", "brand": "komiut", "status": "under_review", "phone": "0712345678", "plate": "KMFA 123A", "colour": "red", "flags": {}, "submitted_at": "2026-12-04T10:00:00+00:00", "items": [{"key": "face", "state": "in_review"}]}], "total": 1, "per_page": 20, "current_page": 1, "last_page": 1}
     */
    public function index(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'status' => ['nullable', Rule::in(array_column(ApplicationStatus::cases(), 'value'))],
            'q' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:32',
            'page' => 'nullable|integer|min:1',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        $query = BodaApplication::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('brand'), fn ($q) => $q->where('brand', $request->input('brand')))
            ->when($request->filled('q'), fn ($q) => $this->search($q, trim((string) $request->input('q'))));

        $meta = $this->pageMeta($query, $request, self::PER_PAGE, 0);
        $rows = $query->with('items')
            ->orderByRaw('coalesce(submitted_at, created_at) desc')->orderByDesc('id')
            ->skip(($meta['current_page'] - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        return response()->json(['applications' => $rows->map(fn (BodaApplication $a): array => ApplicationsView::row($a))->values()] + $meta);
    }

    /**
     * One application
     *
     * Items carry `image_url`: a relative link signed for you, good for 5 minutes
     * (null when there is no file). Holds the decrypted ID number.
     *
     * @authenticated
     *
     * @response 404 {"error": "That application was not found.", "reason": "not_found"}
     */
    public function show(Request $request, string $uuid): JsonResponse
    {
        if (! Str::isUuid($uuid)) {
            return BodaAdminView::notFound('application');
        }

        return $this->detail($request, $uuid);
    }

    /**
     * Review one item
     *
     * ok or fix. reason_en is required for fix (reason_sw optional). Under review
     * or needs_fix; licence and insurance also once approved.
     *
     * @authenticated
     *
     * @bodyParam state string required ok or fix. Example: fix
     * @bodyParam reason_en string Example: Your face is not clear. Take the photo in daylight.
     * @bodyParam reason_sw string Example: Uso wako hauonekani vizuri.
     *
     * @response 409 {"error": "This application is approved and cannot be changed that way.", "reason": "invalid_status", "status": "approved"}
     */
    public function item(Request $request, string $uuid, string $key): JsonResponse
    {
        if (($missing = $this->unknown($uuid, $key)) !== null) {
            return $missing;
        }
        $v = Validator::make($request->all(), [
            'state' => ['required', Rule::in([ItemState::Ok->value, ItemState::Fix->value])],
            'reason_en' => 'nullable|required_if:state,fix|string|max:500',
            'reason_sw' => 'nullable|string|max:500',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        return $this->then($request, $uuid, $this->review->reviewItem(
            $uuid,
            $key,
            ItemState::from((string) $request->input('state')),
            $request->input('reason_en'),
            $request->input('reason_sw'),
            $this->staffId(),
        ));
    }

    /**
     * Set identity
     *
     * The ID number (6-9 digits) and the name on the ID. Stored encrypted with a
     * keyed hash for duplicate checks; sets flags.duplicate_id_number.
     *
     * @authenticated
     *
     * @bodyParam national_id string required Example: 30123456
     * @bodyParam id_name string required Example: Jane Wanjiru Kamau
     */
    public function identity(Request $request, string $uuid): JsonResponse
    {
        if (($missing = $this->unknown($uuid)) !== null) {
            return $missing;
        }
        $request->merge(['national_id' => preg_replace('/\s+/', '', (string) $request->input('national_id', ''))]);
        $v = Validator::make($request->all(), [
            'national_id' => ['required', 'string', 'regex:/^\d{6,9}$/'],
            'id_name' => 'required|string|min:2|max:120',
        ], ['national_id.regex' => 'An ID number is 6 to 9 digits.']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }

        return $this->then($request, $uuid, $this->review->setIdentity(
            $uuid,
            (string) $request->input('national_id'),
            (string) $request->input('id_name'),
            $this->staffId(),
        ));
    }

    /**
     * Set document details
     *
     * Only the keys sent change; null clears. A verified document cannot change.
     *
     * @authenticated
     *
     * @bodyParam licence_number string Example: DL123456
     * @bodyParam licence_expires_on date Example: 2027-06-30
     * @bodyParam insurer string Example: Jubilee
     * @bodyParam insurance_number string Example: INS-998877
     * @bodyParam insurance_expires_on date Example: 2027-01-31
     */
    public function documents(Request $request, string $uuid): JsonResponse
    {
        if (($missing = $this->unknown($uuid)) !== null) {
            return $missing;
        }
        $rules = [
            'licence_number' => 'sometimes|nullable|string|max:40',
            'licence_expires_on' => 'sometimes|nullable|date_format:Y-m-d',
            'insurer' => 'sometimes|nullable|string|max:80',
            'insurance_number' => 'sometimes|nullable|string|max:60',
            'insurance_expires_on' => 'sometimes|nullable|date_format:Y-m-d',
        ];
        $v = Validator::make($request->all(), $rules);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $fields = array_intersect_key($request->all(), $rules);
        if ($fields === []) {
            return response()->json(['errors' => ['documents' => ['Send at least one field.']]], 400);
        }

        return $this->then($request, $uuid, $this->review->setDocuments($uuid, $fields, $this->staffId()));
    }

    /**
     * Verify documents
     *
     * Each one needs its photo, number and an expiry no earlier than today. The
     * photo is deleted once verified and the rider (if any) gets the details.
     *
     * @authenticated
     *
     * @bodyParam licence boolean Example: true
     * @bodyParam insurance boolean Example: true
     *
     * @response 422 {"error": "This document cannot be verified yet.", "reason": "document_incomplete", "document": "licence", "missing": ["expiry"]}
     */
    public function verifyDocuments(Request $request, string $uuid): JsonResponse
    {
        if (($missing = $this->unknown($uuid)) !== null) {
            return $missing;
        }
        $v = Validator::make($request->all(), [
            'licence' => 'sometimes|boolean',
            'insurance' => 'sometimes|boolean',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $docs = array_values(array_filter(BodaApplication::DOCUMENT_KEYS, fn (string $d): bool => $request->boolean($d)));
        if ($docs === []) {
            return response()->json(['errors' => ['documents' => ['Choose licence, insurance or both.']]], 400);
        }

        return $this->then($request, $uuid, $this->review->verifyDocuments($uuid, $docs, $this->staffId()));
    }

    /**
     * Decide
     *
     * approve (under review / needs_fix; face, plate, bike and id_front ok; ID set),
     * reject (reason required) or needs_fix (an item in fix). Approve links the
     * phone's passenger account or creates one, and makes the rider.
     *
     * @authenticated
     *
     * @bodyParam decision string required approve, reject or needs_fix. Example: approve
     * @bodyParam reason string Required to reject. Example: The bike photo is not a motorbike.
     *
     * @response 409 {"error": "This phone belongs to a staff or crew account and cannot be a rider.", "reason": "phone_not_eligible"}
     * @response 409 {"error": "An active rider already has this ID number.", "reason": "id_number_in_use"}
     */
    public function decision(Request $request, string $uuid): JsonResponse
    {
        if (($missing = $this->unknown($uuid)) !== null) {
            return $missing;
        }
        $v = Validator::make($request->all(), [
            'decision' => 'required|in:approve,reject,needs_fix',
            'reason' => 'nullable|required_if:decision,reject|string|max:500',
        ]);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $reason = $request->filled('reason') ? trim((string) $request->input('reason')) : null;

        return $this->then($request, $uuid, $this->review->decide($uuid, (string) $request->input('decision'), $reason, $this->staffId()));
    }

    private function then(Request $request, string $uuid, OnboardingResult $result): JsonResponse
    {
        return $result->ok ? $this->detail($request, $uuid) : $result->toResponse();
    }

    private function detail(Request $request, string $uuid): JsonResponse
    {
        $application = BodaApplication::with('items')->find($uuid);
        if ($application === null) {
            return BodaAdminView::notFound('application');
        }

        return response()->json(['application' => ApplicationsView::detail($application, $this->staffId())]);
    }

    /** 404 for a non-uuid (Postgres would error on it), an unknown application or an unknown item key. */
    private function unknown(string $uuid, ?string $key = null): ?JsonResponse
    {
        if ($key !== null && ! in_array($key, BodaApplication::ITEM_KEYS, true)) {
            return response()->json(['error' => 'That item does not exist.', 'reason' => 'not_found'], 404);
        }
        if (! Str::isUuid($uuid) || ! BodaApplication::whereKey($uuid)->exists()) {
            return BodaAdminView::notFound('application');
        }

        return null;
    }

    private function staffId(): int
    {
        return (int) auth()->id();
    }

    /** Phone by its last 9 digits for an all-number q of 4+ digits; otherwise the plate, ignoring spaces. */
    private function search($query, string $q): void
    {
        $digits = (string) preg_replace('/\D+/', '', $q);
        $tail = preg_match('/[A-Za-z]/', $q) === 1 || strlen($digits) < 4 ? '' : (strlen($digits) >= 9 ? substr($digits, -9) : $digits);
        $plate = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $q));

        $query->where(function ($w) use ($tail, $plate): void {
            if ($tail !== '') {
                $w->orWhere('phone', 'like', '%'.$tail.'%');
            }
            if ($plate !== '') {
                $w->orWhereRaw("replace(plate, ' ', '') like ?", ['%'.$plate.'%']);
            }
        });
    }
}
