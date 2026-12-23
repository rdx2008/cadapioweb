<?php

namespace App\Http\Controllers;

use App\Services\Fiscal\FiscalCatalog;
use App\Services\Fiscal\FiscalDocuments;
use App\Services\Fiscal\FiscalException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use NFePHP\DA\NFe\Danfce;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FiscalDocumentController extends Controller
{
    public function __construct(private FiscalDocuments $documents) {}

    private function document(Request $request, int $id): object
    {
        return DB::table('fiscal_documents')->where('tenant_id', $request->user()->tenant_id)->where('id', $id)->firstOrFail();
    }

    private function wrap(callable $action): void
    {
        try {
            $action();
        } catch (FiscalException $e) {
            throw ValidationException::withMessages(['fiscal' => $e->getMessage()]);
        }
    }

    public function index(Request $request): Response
    {
        $filters = $request->validate(['store_id' => 'nullable|integer|min:1', 'status' => ['nullable', Rule::in(array_keys(FiscalCatalog::STATUSES))]]);
        $tenantId = $request->user()->tenant_id;
        $stores = DB::table('stores')->where('tenant_id', $tenantId)->orderBy('name')->get(['id', 'name']);
        $query = DB::table('fiscal_documents')->join('stores', 'stores.id', '=', 'fiscal_documents.store_id')->where('fiscal_documents.tenant_id', $tenantId)
            ->when(! empty($filters['store_id']), fn ($q) => $q->where('fiscal_documents.store_id', $filters['store_id']))->when(! empty($filters['status']), fn ($q) => $q->where('fiscal_documents.status', $filters['status']));
        $counts = DB::table('fiscal_documents')->where('tenant_id', $tenantId)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $documents = $query->select('fiscal_documents.*', 'stores.name as store_name')->orderByDesc('fiscal_documents.id')->paginate(25)->withQueryString();

        return response()->view('fiscal.index', compact('documents', 'stores', 'filters', 'counts'))->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $id): Response
    {
        $document = $this->document($request, $id);
        $events = DB::table('fiscal_document_events')->where('fiscal_document_id', $id)->orderByDesc('id')->get();
        $order = DB::table('orders')->where('id', $document->order_id)->first();

        return response()->view('fiscal.show', compact('document', 'events', 'order'))->header('Cache-Control', 'private, no-store');
    }

    public function emit(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['consumer_document' => 'nullable|string|max:20', 'consumer_name' => 'nullable|string|max:120']);
        $order = DB::table('orders')->where('tenant_id', $request->user()->tenant_id)->where('id', $id)->firstOrFail();
        $this->wrap(function () use ($request, $order, $data): void {
            $document = $this->documents->enqueue($order->tenant_id, $order->id, $request->user()->id, $data['consumer_document'] ?? null, $data['consumer_name'] ?? null);
            $this->documents->process($document->id);
        });

        return redirect()->route('fiscal.documents.show', DB::table('fiscal_documents')->where('order_id', $order->id)->orderByDesc('id')->value('id'))->with('success', 'Nota enviada. Confira a situação abaixo.');
    }

    public function retry(Request $request, int $id): RedirectResponse
    {
        $document = $this->document($request, $id);
        $this->wrap(fn () => $this->documents->retry($document->tenant_id, $id, $request->user()->id));

        return back()->with('success', 'Nota reenviada. Confira a situação.');
    }

    public function consult(Request $request, int $id): RedirectResponse
    {
        $document = $this->document($request, $id);
        $this->wrap(fn () => $this->documents->consult($document->tenant_id, $id));

        return back()->with('success', 'Situação consultada na SEFAZ.');
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:15|max:255', 'confirmation' => 'accepted']);
        $document = $this->document($request, $id);
        $this->wrap(fn () => $this->documents->cancel($document->tenant_id, $id, $data['reason'], $request->user()->id));

        return back()->with('success', 'Nota cancelada na SEFAZ.');
    }

    public function xml(Request $request, int $id): StreamedResponse
    {
        $document = $this->document($request, $id);
        $path = $document->authorized_xml_path ?: $document->xml_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, 'NFCe-'.$document->access_key.'.xml', ['Content-Type' => 'application/xml', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function danfce(Request $request, int $id): Response
    {
        $document = $this->document($request, $id);
        abort_unless($document->authorized_xml_path && in_array($document->status, ['authorized', 'cancelled'], true) && Storage::disk('local')->exists($document->authorized_xml_path), 404);
        $danfce = new Danfce(Storage::disk('local')->get($document->authorized_xml_path));
        $danfce->setPaperWidth(80);
        if ($document->status === 'cancelled') {
            $danfce->setAsCanceled();
        }

        return response($danfce->render(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="DANFCE-'.$document->access_key.'.pdf"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
