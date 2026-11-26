<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceFile;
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

    private const MAX_FILES = 10;

    public function index(Request $request, int $supplier)
    {
        $model = $this->supplier($request, $supplier);
        $input = $request->validate(['status' => ['nullable', Rule::in(['unpaid', 'overdue', 'paid', 'cancelled'])]]);

        $invoices = $model->invoices()->with('files')->orderByDesc('invoice_date')->orderByDesc('id')->get();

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
                ...Arr::except($input, ['files']),
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
            ]);
            $this->storeFiles($invoice, $request->file('files', []), $request->user()->id);

            return $invoice;
        });

        return response()->json(['data' => $this->payload($invoice->fresh('files')), 'message' => 'Invoice added successfully.'], 201);
    }

    public function show(Request $request, int $supplier, int $invoice)
    {
        return response()->json(['data' => $this->payload($this->invoice($request, $supplier, $invoice)->load('files'))]);
    }

    public function update(Request $request, int $supplier, int $invoice)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        $input = $this->validated($request, $model->supplier, $model);
        $model->update([...$input, 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh('files')), 'message' => 'Invoice updated successfully.']);
    }

    /** Adds one or more files to an invoice (up to MAX_FILES in total). */
    public function addFiles(Request $request, int $supplier, int $invoice)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        $room = max(0, self::MAX_FILES - $model->files()->count());
        $request->validate(['files' => ['required', 'array', 'min:1', 'max:'.$room], 'files.*' => $this->fileRules()], $this->fileMessages() + ['files.max' => "An invoice can have up to ".self::MAX_FILES.' files.']);
        $this->storeFiles($model, $request->file('files'), $request->user()->id);
        $model->update(['updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh('files')), 'message' => 'Files saved successfully.']);
    }

    public function deleteFile(Request $request, int $supplier, int $invoice, int $file)
    {
        $model = $this->invoice($request, $supplier, $invoice);
        $record = $model->files()->findOrFail($file);
        Storage::disk(self::DISK)->delete($record->file_path);
        $record->delete();
        $model->update(['updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->payload($model->fresh('files')), 'message' => 'File removed.']);
    }

    public function file(Request $request, int $supplier, int $invoice, int $file)
    {
        $record = $this->invoice($request, $supplier, $invoice)->files()->findOrFail($file);
        abort_unless(Storage::disk(self::DISK)->exists($record->file_path), 404);

        $inline = $request->boolean('inline');

        return Storage::disk(self::DISK)->response($record->file_path, $record->file_name, [
            'Content-Type' => $record->file_mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.addcslashes($record->file_name, '"\\').'"; filename*=UTF-8\'\''.rawurlencode($record->file_name),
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
            $rules['files'] = ['nullable', 'array', 'max:'.self::MAX_FILES];
            $rules['files.*'] = $this->fileRules();
        }
        $input = $request->validate($rules, $this->fileMessages() + ['invoice_number.unique' => 'This supplier already has an invoice with this number.', 'due_date.after_or_equal' => 'The due date cannot be before the invoice date.']);

        $input = collect($input)->map(fn ($value, $key) => is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value)->all();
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

    private function fileRules(): array
    {
        return ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'];
    }

    private function fileMessages(): array
    {
        return ['files.*.mimes' => 'Upload PDF, JPG or PNG files only.', 'files.*.max' => 'Each file must be 10 MB or smaller.', 'files.max' => 'An invoice can have up to '.self::MAX_FILES.' files.'];
    }

    /** @param  array<int, \Illuminate\Http\UploadedFile>  $files */
    private function storeFiles(SupplierInvoice $invoice, array $files, int $userId): void
    {
        foreach ($files as $file) {
            $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
            $path = $file->storeAs('supplier-invoices/'.$invoice->supplier_id, Str::ulid().'.'.$extension, self::DISK);
            $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', basename($file->getClientOriginalName())) ?: 'invoice.'.$extension;
            $invoice->files()->create([
                'file_path' => $path, 'file_name' => mb_substr($name, 0, 190),
                'file_mime' => $file->getMimeType() ?: 'application/octet-stream', 'file_size' => $file->getSize(), 'created_by' => $userId,
            ]);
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
            'files' => $invoice->files->map(fn (SupplierInvoiceFile $file) => ['id' => $file->id, 'name' => $file->file_name, 'mime' => $file->file_mime, 'size' => $file->file_size])->values()->all(),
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
