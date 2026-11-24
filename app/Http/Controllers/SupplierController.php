<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Suppliers directory: Service, Company, Contact person, Contact no., Email, Country. Works like Contacts. */
class SupplierController extends Controller
{
    private const SORTS = ['company', 'service', 'country', 'contact_person', 'created_at'];

    public function index(Request $request)
    {
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'service' => ['nullable', 'array', 'max:50'],
            'service.*' => ['string', 'max:255'],
            'country' => ['nullable', 'array', 'max:50'],
            'country.*' => ['string', 'max:255'],
            'sort_by' => ['nullable', Rule::in(self::SORTS)],
            'sort_direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $page = $this->filtered($request, $input)
            ->when(
                isset($input['sort_by']),
                fn ($query) => $query->orderBy($input['sort_by'], $input['sort_direction'] ?? 'asc')->orderBy('id'),
                fn ($query) => $query->latest('id')
            )
            ->paginate((int) ($input['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (Supplier $supplier) => $this->payload($supplier))->all(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /** Distinct services and countries (active suppliers), for the filter menus. */
    public function filters(Request $request)
    {
        $base = Supplier::forTenant($request->user()->microsoft_tenant_id)->where('status', Supplier::STATUS_ACTIVE);

        return response()->json(['data' => [
            'services' => (clone $base)->distinct()->orderBy('service')->pluck('service')->all(),
            'countries' => (clone $base)->distinct()->orderBy('country')->pluck('country')->all(),
        ]]);
    }

    public function store(Request $request)
    {
        $input = $this->validated($request);
        $supplier = Supplier::create([
            ...$input,
            'status' => Supplier::STATUS_ACTIVE,
            'microsoft_tenant_id' => $request->user()->microsoft_tenant_id,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $this->payload($supplier), 'message' => 'Supplier created successfully.'], 201);
    }

    public function show(Request $request, int $supplier)
    {
        return response()->json(['data' => $this->payload($this->find($request, $supplier))]);
    }

    public function update(Request $request, int $supplier)
    {
        $model = $this->find($request, $supplier);
        $model->update([...$this->validated($request, $model), 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh()), 'message' => 'Supplier updated successfully.']);
    }

    public function updateStatus(Request $request, int $supplier)
    {
        $model = $this->find($request, $supplier);
        $input = $request->validate(['status' => ['required', Rule::in([Supplier::STATUS_ACTIVE, Supplier::STATUS_ARCHIVED])]]);
        $archive = $input['status'] === Supplier::STATUS_ARCHIVED;

        $model->forceFill([
            'status' => $input['status'],
            'archived_at' => $archive ? now() : null,
            'archived_by' => $archive ? $request->user()->id : null,
            'updated_by' => $request->user()->id,
        ])->save();

        return response()->json([
            'data' => $this->payload($model->fresh()),
            'message' => $archive ? 'Supplier archived successfully.' : 'Supplier reactivated successfully.',
        ]);
    }

    /** Shared by the list and the export. */
    public function filtered(Request $request, array $input)
    {
        $search = trim((string) ($input['search'] ?? ''));

        return Supplier::forTenant($request->user()->microsoft_tenant_id)
            ->where('status', $input['status'] ?? Supplier::STATUS_ACTIVE)
            ->when($input['service'] ?? null, fn ($query, $values) => $query->whereIn('service', $values))
            ->when($input['country'] ?? null, fn ($query, $values) => $query->whereIn('country', $values))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(fn ($nested) => $nested->where('company', 'like', $like)
                    ->orWhere('service', 'like', $like)
                    ->orWhere('contact_person', 'like', $like)
                    ->orWhere('contact_number', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('country', 'like', $like));
            });
    }

    private function validated(Request $request, ?Supplier $current = null): array
    {
        $rules = [
            'service' => ['required', 'string', 'max:255'],
            'company' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email:rfc', 'max:255', Rule::unique('suppliers', 'email')->ignore($current?->id)],
            'country' => ['required', 'string', 'max:255'],
        ];
        if ($current) { // PATCH: only validate what was sent
            $rules = collect($rules)->map(fn ($rule) => ['sometimes', ...$rule])->all();
        }

        return collect($request->validate($rules))
            ->map(fn ($value) => is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value)
            ->all();
    }

    private function find(Request $request, int $id): Supplier
    {
        return Supplier::forTenant($request->user()->microsoft_tenant_id)->findOrFail($id);
    }

    private function payload(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id,
            'service' => $supplier->service,
            'company' => $supplier->company,
            'contact_person' => $supplier->contact_person,
            'contact_number' => $supplier->contact_number,
            'email' => $supplier->email,
            'country' => $supplier->country,
            'status' => $supplier->status,
            'archived_at' => $supplier->archived_at,
            'created_at' => $supplier->created_at,
            'updated_at' => $supplier->updated_at,
        ];
    }
}
