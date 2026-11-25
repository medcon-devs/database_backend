<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\SupplierInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Invoices of one supplier: list with totals, add, edit, pay, cancel and one private file each. */
class SupplierInvoiceController extends Controller
{
    private const DISK = 'local';

    public function index(Request $request, int $supplier)
    {
        $model = $this->supplier($request, $supplier);
        $input = $request->validate(['status' => ['nullable', Rule::in(['unpaid', 'overdue', 'paid', 'cancelled'])]]);

        $invoices = $model->invoices()->orderByDesc('invoice_date')->orderByDesc('id')->get();

        return response()->json(['data' => [
            'invoices' => $invoices->filter(fn (SupplierInvoice $invoice) => ! isset($input['status']) || $invoice->displayStatus() === $input['status'])
                ->map(fn (SupplierInvoice $invoice) => $this->payload($invoice))->values()->all(),
            'summary' => $this->summary($invoices),
        ]]);
    }

    public function store(Request $request, int $supplier)
    {
        $model = $this->supplier($request, $supplier);
        if ($model->status === Supplier::STATUS_ARCHIVED) {
            return $this->fail('This supplier is archived. Reactivate it before adding invoices.', 422);
        }
        $input = $this->validated($request, $model);

        $invoice = DB::transaction(function () use ($request, $model, $input) {
            $invoice = $model->invoices()->create([
                ...Arr::except($input, ['file']),
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
            ]);
            if ($request->hasFile('file')) {
                $this->storeFile($invoice, $request->file('file'));
            }

            return $invoice;
        });

        return response()->json(['data' => $this->payload($invoice->fresh()), 'message' => 'Invoice added successfully.'], 201);
    }

    public function show(Request $request, int $supplier, int $invoice)
    {
        return response()->json(['data' => $this->payload($this->invoice($request, $supplier, $invoice))]);
    }

    public function update(Request $request, int $supplier, int $invoice)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        $input = $this->validated($request, $model->supplier, $model);
        $model->update([...$input, 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh()), 'message' => 'Invoice updated successfully.']);
    }

    /** Replaces (or adds) the invoice file. */
    public function uploadFile(Request $request, int $supplier, int $invoice)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        $request->validate(['file' => $this->fileRules(true)], $this->fileMessages());
        $this->storeFile($model, $request->file('file'));
        $model->update(['updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh()), 'message' => 'File saved successfully.']);
    }

    public function deleteFile(Request $request, int $supplier, int $invoice)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        $this->removeFile($model);
        $model->update(['file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size' => null, 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh()), 'message' => 'File removed.']);
    }

    public function file(Request $request, int $supplier, int $invoice)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        abort_unless($model->file_path && Storage::disk(self::DISK)->exists($model->file_path), 404);

        $inline = $request->boolean('inline');

        return Storage::disk(self::DISK)->response($model->file_path, $model->file_name, [
            'Content-Type' => $model->file_mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.addcslashes($model->file_name, '"\\').'"; filename*=UTF-8\'\''.rawurlencode($model->file_name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function validated(Request $request, Supplier $supplier, ?SupplierInvoice $current = null): array
    {
        $rules = [
            'invoice_number' => ['required', 'string', 'max:100', Rule::unique('supplier_invoices', 'invoice_number')->where('supplier_id', $supplier->id)->ignore($current?->id)],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'status' => ['nullable', Rule::in([SupplierInvoice::STATUS_UNPAID, SupplierInvoice::STATUS_PAID, SupplierInvoice::STATUS_CANCELLED])],
            'paid_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
        if ($current) { // PATCH: only what was sent
            $rules = collect($rules)->map(fn ($rule) => ['sometimes', ...$rule])->all();
        } else {
            $rules['file'] = $this->fileRules(false);
        }
        $input = $request->validate($rules, $this->fileMessages() + ['invoice_number.unique' => 'This supplier already has an invoice with this number.', 'due_date.after_or_equal' => 'The due date cannot be before the invoice date.']);

        $input = collect($input)->map(fn ($value, $key) => is_string($value) && $key !== 'file' ? (trim($value) === '' ? null : trim($value)) : $value)->all();
        if (isset($input['currency'])) {
            $input['currency'] = strtoupper($input['currency']);
        }
        if (! $current) {
            $input['status'] ??= SupplierInvoice::STATUS_UNPAID;
        } elseif (array_key_exists('status', $input) && $input['status'] === null) {
            unset($input['status']);
        }
        // A paid invoice has a payment date (today if none was given); other statuses have none.
        $status = $input['status'] ?? $current?->status;
        if (array_key_exists('status', $input) || array_key_exists('paid_at', $input)) {
            $input['paid_at'] = $status === SupplierInvoice::STATUS_PAID ? ($input['paid_at'] ?? $current?->paid_at?->toDateString() ?? now()->toDateString()) : null;
        }

        return $input;
    }

    private function fileRules(bool $required): array
    {
        return [$required ? 'required' : 'nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'];
    }

    private function fileMessages(): array
    {
        return ['file.mimes' => 'Upload a PDF, JPG or PNG file.', 'file.max' => 'The file must be 10 MB or smaller.'];
    }

    private function storeFile(SupplierInvoice $invoice, $file): void
    {
        $this->removeFile($invoice);
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $path = $file->storeAs('supplier-invoices/'.$invoice->supplier_id, Str::ulid().'.'.$extension, self::DISK);
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', basename($file->getClientOriginalName())) ?: 'invoice.'.$extension;
        $invoice->update([
            'file_path' => $path, 'file_name' => mb_substr($name, 0, 190),
            'file_mime' => $file->getMimeType() ?: 'application/octet-stream', 'file_size' => $file->getSize(),
        ]);
    }

    private function removeFile(SupplierInvoice $invoice): void
    {
        if ($invoice->file_path) {
            Storage::disk(self::DISK)->delete($invoice->file_path);
        }
    }

    /** Totals per currency of the invoices that still count (cancelled ones never do). */
    private function summary($invoices): array
    {
        return $invoices->reject(fn (SupplierInvoice $invoice) => $invoice->status === SupplierInvoice::STATUS_CANCELLED)
            ->groupBy('currency')
            ->map(function ($group, $currency) {
                $sum = fn ($items) => round((float) $items->sum(fn ($invoice) => (float) $invoice->amount), 2);

                return [
                    'currency' => $currency,
                    'outstanding' => $sum($group->where('status', SupplierInvoice::STATUS_UNPAID)),
                    'overdue' => $sum($group->filter(fn (SupplierInvoice $invoice) => $invoice->displayStatus() === 'overdue')),
                    'paid' => $sum($group->where('status', SupplierInvoice::STATUS_PAID)),
                    'count' => $group->count(),
                ];
            })->values()->all();
    }

    private function payload(SupplierInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'supplier_id' => $invoice->supplier_id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'amount' => (float) $invoice->amount,
            'currency' => $invoice->currency,
            'status' => $invoice->status,
            'display_status' => $invoice->displayStatus(),
            'paid_at' => $invoice->paid_at?->toDateString(),
            'notes' => $invoice->notes,
            'file' => $invoice->file_path ? ['name' => $invoice->file_name, 'mime' => $invoice->file_mime, 'size' => $invoice->file_size] : null,
            'created_at' => $invoice->created_at,
            'updated_at' => $invoice->updated_at,
        ];
    }

    private function supplier(Request $request, int $id): Supplier
    {
        return Supplier::forTenant($request->user()->microsoft_tenant_id)->findOrFail($id);
    }

    private function invoice(Request $request, int $supplier, int $invoice): SupplierInvoice
    {
        return $this->supplier($request, $supplier)->invoices()->findOrFail($invoice);
    }

    private function fail(string $message, int $status)
    {
        return response()->json(['message' => $message, 'errors' => ['supplier' => [$message]]], $status);
    }
}
