<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Erp\InvalidPackage;
use App\Domain\Erp\PackageFormat;
use App\Domain\Erp\PackageIngest;
use App\Domain\Erp\PackageSignature;
use App\Http\Controllers\Controller;
use App\Models\ErpSource;
use App\Models\IntegrationHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ErpPackageController extends Controller
{
    public function store(Request $request, string $source, PackageSignature $signature, PackageIngest $ingest): JsonResponse
    {
        $erpSource = ErpSource::where('code', $source)->first();
        if (! $erpSource) {
            return response()->json(['error' => 'Nepoznat izvor.'], 404);
        }

        $body = $request->getContent();
        $error = $signature->verify(
            $erpSource, $body,
            $request->header(PackageFormat::SIGNATURE_HEADER),
            $request->header(PackageFormat::NONCE_HEADER),
            $request->header(PackageFormat::TIMESTAMP_HEADER),
        );
        if ($error !== null) {
            IntegrationHealth::updateOrCreate(['integration' => 'erp_'.$erpSource->code], ['status' => 'error', 'last_attempt_at' => now(), 'message' => 'Odbijen paket: '.$error]);

            return response()->json(['error' => $error], 401);
        }

        $package = json_decode($body, true);
        if (! is_array($package)) {
            return response()->json(['error' => 'Tijelo nije ispravan JSON.'], 422);
        }

        try {
            $result = $ingest->ingest($erpSource, $package);
        } catch (InvalidPackage $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json([
            'status' => $result['status'],
            'package_id' => $result['package']->package_id,
            'new_records' => $result['new_records'],
            'skipped_records' => $result['skipped_records'],
            'last_sequence' => $erpSource->fresh()->last_sequence,
        ], $result['status'] === 'duplicate' ? 200 : 201);
    }
}
