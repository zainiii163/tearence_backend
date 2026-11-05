<?php

namespace App\Http\Controllers;

use App\Models\BusinessDepartmentRecord;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\StaffManagement;
use App\Support\DepartmentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Business departments: each one lists its areas, the team members who can see it and
 * simple records per area. Access is checked per area (none / view / edit).
 */
class BusinessDepartmentController extends Controller
{
    private function context($id): array
    {
        $user = auth('api')->user();
        abort_unless($user, 401, 'Unauthenticated');
        $business = CustomerBusiness::findOrFail($id);
        $customerId = (int) $user->customer_id;
        $isOwner = DepartmentAccess::isOwner($business, $customerId);
        abort_unless($isOwner || DepartmentAccess::staffFor($business, $customerId), 403, 'You are not part of this business team.');

        return [$business, $customerId, $isOwner];
    }

    private function department(string $dept): array
    {
        $def = DepartmentAccess::catalog()[$dept] ?? null;
        abort_unless($def, 404, 'Department not found');

        return $def;
    }

    /** People who can see at least one area of this department (the owner is listed too). */
    private function people(CustomerBusiness $business, string $dept): array
    {
        $out = [];
        $owner = Customer::find($business->customer_id);
        $out[] = [
            'member_id' => null, 'name' => trim(($owner->first_name ?? '').' '.($owner->last_name ?? '')),
            'email' => $owner->email ?? null, 'role' => 'owner', 'job_title_label' => 'Business owner',
            'areas' => DepartmentAccess::defaultsFor('admin')[$dept],
        ];
        StaffManagement::where('entity_type', 'business')->where('entity_id', $business->id)->where('is_active', true)
            ->with('staffMember')->get()->each(function ($row) use (&$out, $dept) {
                $areas = DepartmentAccess::permissionsOf($row)[$dept] ?? [];
                if (! DepartmentAccess::hasAnyAccess($areas)) {
                    return;
                }
                $p = $row->staffMember;
                $out[] = [
                    'member_id' => $row->staff_id, 'name' => trim(($p->first_name ?? '').' '.($p->last_name ?? '')),
                    'email' => $p->email ?? null, 'role' => $row->role === 'admin' ? 'manager' : $row->role,
                    'job_title_label' => \App\Support\BusinessTeamRoles::label($row->job_title), 'areas' => $areas,
                ];
            });

        return $out;
    }

    /** All departments the caller may open, with counts. */
    public function index($id): JsonResponse
    {
        [$business, $customerId, $isOwner] = $this->context($id);
        $levels = DepartmentAccess::levelsFor($business, $customerId);
        $staff = StaffManagement::where('entity_type', 'business')->where('entity_id', $business->id)->where('is_active', true)->get();

        $departments = [];
        foreach (DepartmentAccess::catalog() as $key => $def) {
            if (! DepartmentAccess::hasAnyAccess($levels[$key])) {
                continue;
            }
            $departments[] = [
                'key' => $key, 'label' => $def['label'], 'summary' => $def['summary'],
                'area_count' => count($def['areas']),
                'people_count' => 1 + $staff->filter(fn ($s) => DepartmentAccess::hasAnyAccess(DepartmentAccess::permissionsOf($s)[$key] ?? []))->count(),
                'can_edit' => in_array('edit', $levels[$key], true),
            ];
        }

        return response()->json(['success' => true, 'data' => ['departments' => $departments, 'is_owner' => $isOwner]]);
    }

    /** One department: its areas (with the caller's level) and the people in it. */
    public function show($id, string $dept): JsonResponse
    {
        [$business, $customerId, $isOwner] = $this->context($id);
        $def = $this->department($dept);
        $levels = DepartmentAccess::levelsFor($business, $customerId)[$dept];
        abort_unless(DepartmentAccess::hasAnyAccess($levels), 403, 'You do not have access to this department.');

        $areas = [];
        foreach ($def['areas'] as $key => $label) {
            if (($levels[$key] ?? 'none') === 'none') {
                continue;
            }
            $areas[] = [
                'key' => $key, 'label' => $label, 'access' => $levels[$key],
                'record_count' => BusinessDepartmentRecord::where('business_id', $business->id)->where('department', $dept)->where('area', $key)->count(),
            ];
        }

        return response()->json(['success' => true, 'data' => [
            'key' => $dept, 'label' => $def['label'], 'summary' => $def['summary'],
            'areas' => $areas, 'people' => $this->people($business, $dept), 'is_owner' => $isOwner,
        ]]);
    }

    public function records($id, string $dept, string $area): JsonResponse
    {
        [$business, $customerId] = $this->context($id);
        $this->department($dept);
        abort_unless(DepartmentAccess::level($business, $customerId, $dept, $area) !== 'none', 403, 'You do not have access to this area.');

        $rows = BusinessDepartmentRecord::where('business_id', $business->id)->where('department', $dept)->where('area', $area)
            ->latest()->limit(200)->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'], 'details' => ['nullable', 'string', 'max:5000'],
            'status' => ['nullable', 'in:open,in_progress,done'], 'due_date' => ['nullable', 'date'],
        ];
    }

    private function requireEdit($business, int $customerId, string $dept, string $area): void
    {
        $this->department($dept);
        abort_unless(DepartmentAccess::level($business, $customerId, $dept, $area) === 'edit', 403, 'You can view this area but not change it.');
    }

    public function storeRecord(Request $request, $id, string $dept, string $area): JsonResponse
    {
        [$business, $customerId] = $this->context($id);
        $this->requireEdit($business, $customerId, $dept, $area);
        $data = $request->validate($this->rules());

        $row = BusinessDepartmentRecord::create($data + [
            'business_id' => $business->id, 'department' => $dept, 'area' => $area, 'created_by' => $customerId,
        ]);

        return response()->json(['success' => true, 'data' => $row], 201);
    }

    public function updateRecord(Request $request, $id, string $dept, string $area, int $recordId): JsonResponse
    {
        [$business, $customerId] = $this->context($id);
        $this->requireEdit($business, $customerId, $dept, $area);
        $row = BusinessDepartmentRecord::where('business_id', $business->id)->where('department', $dept)->where('area', $area)->findOrFail($recordId);
        $row->update($request->validate($this->rules()));

        return response()->json(['success' => true, 'data' => $row]);
    }

    public function destroyRecord($id, string $dept, string $area, int $recordId): JsonResponse
    {
        [$business, $customerId] = $this->context($id);
        $this->requireEdit($business, $customerId, $dept, $area);
        BusinessDepartmentRecord::where('business_id', $business->id)->where('department', $dept)->where('area', $area)->findOrFail($recordId)->delete();

        return response()->json(['success' => true]);
    }
}
