<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions;
use App\Domain\Audit\Audit;
use App\Domain\Documents\DocumentPipeline;
use App\Domain\Documents\DocumentService;
use App\Domain\Documents\FileIntake;
use App\Domain\Documents\IntakeException;
use App\Domain\Money\Money;
use App\Models\Document;
use App\Models\Partner;
use App\Models\StoredFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Enin inbox: prijem, pregled originala uz polja, potvrda zaglavlja. Odobrenje obaveze je u modulu Obaveze (Miloš).
 */
class DocumentsController extends Controller
{
    public function index(Request $request): View|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless($request->user()->can(Permissions::DOCUMENTS_VIEW), 403);
        $orgId = $request->user()->organization_id;
        $status = $request->query('status');
        $q = trim((string) $request->query('q'));

        $query = Document::with(['partner', 'file', 'creator'])->where('organization_id', $orgId)->whereNull('parent_document_id')
            ->when($status, fn ($qq) => $qq->where('status', $status))
            ->when($q !== '', fn ($qq) => $qq->where(fn ($w) => $w->where('number', 'like', "%$q%")->orWhereHas('partner', fn ($p) => $p->where('name', 'like', "%$q%"))->orWhereHas('file', fn ($f) => $f->where('original_name', 'like', "%$q%"))))
            ->orderByDesc('created_at');

        if ($request->filled('export')) {
            $types = ['invoice' => 'Faktura', 'proforma' => 'Predračun', 'advance_invoice' => 'Avansna faktura', 'final_invoice' => 'Konačna faktura', 'credit_note' => 'Knjižno odobrenje', 'delivery_note' => 'Otpremnica', 'goods_receipt' => 'Prijemnica', 'customs' => 'Carinska deklaracija', 'transport' => 'Transport', 'contract' => 'Ugovor', 'statement' => 'Izvod', 'other' => 'Ostalo', 'unknown' => 'Nepoznato'];

            return app(\App\Domain\Export\Exporter::class)->stream('fakture-inbox', [
                ['key' => 'id', 'label' => 'ID', 'type' => 'int'], ['key' => 'received', 'label' => 'Primljeno', 'type' => 'datetime'], ['key' => 'type', 'label' => 'Tip'], ['key' => 'direction', 'label' => 'Smjer'],
                ['key' => 'partner', 'label' => 'Partner'], ['key' => 'number', 'label' => 'Broj'], ['key' => 'document_date', 'label' => 'Datum', 'type' => 'date'], ['key' => 'due_date', 'label' => 'Dospijeće', 'type' => 'date'],
                ['key' => 'total_amount', 'label' => 'Iznos', 'type' => 'money'], ['key' => 'currency', 'label' => 'Valuta'], ['key' => 'status', 'label' => 'Status'], ['key' => 'file', 'label' => 'Fajl'],
            ], (clone $query)->limit(5000)->get()->map(fn ($d) => [
                'id' => $d->id, 'received' => $d->created_at->timezone('Europe/Sarajevo'), 'type' => $types[$d->type] ?? $d->type, 'direction' => $d->direction === 'in' ? 'ulazni' : ($d->direction === 'out' ? 'izlazni' : ''),
                'partner' => $d->partner?->name, 'number' => $d->number, 'document_date' => $d->document_date, 'due_date' => $d->due_date, 'total_amount' => $d->total_amount, 'currency' => $d->currency, 'status' => $d->status, 'file' => $d->file?->original_name,
            ]), (string) $request->query('export'), $request->user(), ['status' => $status, 'q' => $q]);
        }

        $counts = Document::where('organization_id', $orgId)->whereNull('parent_document_id')->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return view('documents.index', [
            'documents' => $query->paginate(50)->withQueryString(),
            'counts' => $counts,
            'status' => $status,
            'q' => $q,
            'sumFiltered' => (clone $query)->whereNotNull('total_amount')->where('currency', 'BAM')->sum('total_amount'),
        ]);
    }

    public function store(Request $request, FileIntake $intake, DocumentService $documents, DocumentPipeline $pipeline): RedirectResponse
    {
        abort_unless($request->user()->can(Permissions::DOCUMENTS_UPLOAD), 403);
        $request->validate(['files' => 'required|array|min:1|max:30', 'files.*' => 'file|max:'.(config('documents.max_size_mb') * 1024)]);
        $user = $request->user();
        $ok = [];
        $problems = [];

        foreach ($request->file('files') as $upload) {
            try {
                $file = $intake->store($upload, $user->organization, $user, FileIntake::SOURCE_UPLOAD);
            } catch (IntakeException $e) {
                $problems[] = $upload->getClientOriginalName().': '.$e->getMessage();

                continue;
            }
            if ($file->quarantine_status === StoredFile::QUARANTINE_REJECTED) {
                $problems[] = $upload->getClientOriginalName().': '.$file->quarantine_note;

                continue;
            }
            if (($file->duplicateUpload ?? false) && $file->documents()->exists()) {
                $existing = $file->documents()->first();
                $problems[] = $upload->getClientOriginalName().': isti fajl već postoji kao dokument #'.$existing->id.' (isti sadržaj ne pravi novu obavezu).';

                continue;
            }
            $document = $documents->createFromFile($file, $user);
            $pipeline->run($document);
            $ok[] = $document;
        }

        $msg = count($ok) ? 'Zaprimljeno: '.collect($ok)->map(fn ($d) => '#'.$d->id)->join(', ').'.' : null;
        $redirect = count($ok) === 1 ? redirect()->route('documents.show', $ok[0]) : redirect()->route('documents.index');
        if ($msg) {
            $redirect->with('status', $msg);
        }
        if ($problems) {
            $redirect->with('warning', implode(' ', $problems));
        }

        return $redirect;
    }

    public function show(Request $request, Document $document): View
    {
        $this->authorizeView($request, $document);
        $document->load(['file', 'partner', 'pages', 'fields', 'ocrJobs', 'possibleDuplicateOf', 'children', 'creator', 'verifier', 'invoices']);
        $fields = $document->fields->groupBy('field')->map(fn ($g) => $g->sortByDesc('confirmed')->sortByDesc('confidence')->first());

        return view('documents.show', [
            'document' => $document,
            'fields' => $fields,
            'partners' => Partner::where('organization_id', $document->organization_id)->orderBy('name')->get(['id', 'name', 'tax_id']),
            'canVerify' => $request->user()->can(Permissions::INVOICES_VERIFY) && in_array($document->status, [Document::STATUS_RECEIVED, Document::STATUS_RECOGNIZED], true),
            'duplicates' => app(\App\Domain\Documents\DuplicateHint::class)->forDocument($document),
        ]);
    }

    public function original(Request $request, Document $document): StreamedResponse
    {
        $this->authorizeView($request, $document);
        $file = $document->file;
        app(Audit::class)->record('document.original_viewed', $document);
        $disk = \Illuminate\Support\Facades\Storage::disk(config('documents.disk'));

        return $disk->response($file->storage_key, $file->original_name, ['Content-Type' => $file->detected_mime ?? $file->mime, 'X-Robots-Tag' => 'noindex'], 'inline');
    }

    public function confirm(Request $request, Document $document, DocumentService $documents, Audit $audit): RedirectResponse
    {
        $this->authorizeView($request, $document);
        abort_unless($request->user()->can(Permissions::INVOICES_VERIFY), 403);
        if (! in_array($document->status, [Document::STATUS_RECEIVED, Document::STATUS_RECOGNIZED], true)) {
            return back()->with('error', 'Dokument nije u statusu koji se može potvrditi.');
        }

        $data = $request->validate([
            'type' => 'required|in:'.implode(',', Document::TYPES),
            'direction' => 'required|in:in,out',
            'partner_id' => 'required|exists:partners,id',
            'number' => 'required|string|max:80',
            'document_date' => 'required|date',
            'due_date' => 'nullable|date',
            'currency' => 'required|in:BAM,EUR,USD',
            'total_amount' => 'required|string',
            'reason' => 'nullable|string|max:255',
        ]);
        $total = Money::parse($data['total_amount']);
        if ($total === null) {
            return back()->withErrors(['total_amount' => 'Iznos nije čitljiv. Unesi ga u formatu 1.234,56.'])->withInput();
        }
        $data['total_amount'] = $total;

        $documents->updateHeader($document, $data, $request->user(), $data['reason'] ?? 'Ena potvrdila zaglavlje');
        $document->fields()->whereIn('field', ['number', 'issue_date', 'due_date', 'total_amount', 'currency', 'document_type'])->update(['confirmed' => true, 'confirmed_by' => $request->user()->id]);
        $documents->setStatus($document, Document::STATUS_VERIFIED, $request->user(), 'Zaglavlje potvrđeno');
        $audit->record('document.verified', $document, null, $data);

        return redirect()->route('documents.show', $document)->with('status', 'Zaglavlje potvrđeno. Obaveza čeka odobrenje direktora.');
    }

    public function reject(Request $request, Document $document, DocumentService $documents): RedirectResponse
    {
        $this->authorizeView($request, $document);
        abort_unless($request->user()->can(Permissions::INVOICES_VERIFY), 403);
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $document->reject_reason = $data['reason'];
        $document->save();
        $documents->setStatus($document, Document::STATUS_REJECTED, $request->user(), $data['reason']);

        return redirect()->route('documents.index')->with('status', 'Dokument #'.$document->id.' odbijen.');
    }

    private function authorizeView(Request $request, Document $document): void
    {
        abort_unless($request->user()->can(Permissions::DOCUMENTS_VIEW), 403);
        abort_unless($document->organization_id === $request->user()->organization_id, 404);
    }
}
