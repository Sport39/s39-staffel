<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use S39Staffel\Services\MemberPriceService;

/**
 * Diagnose (nur lesen): /rest/s39staffel/mitgliederpreis?variationId=123
 * Zeigt Mitgliederpreis, normalen Shop-Preis und was der Lauf tun wuerde.
 */
class MemberPriceController extends Controller
{
    /** Manueller Lauf: /rest/s39staffel/mitgliederpreis/lauf?seiten=2 */
    public function run(Request $request, Response $response, MemberPriceService $service)
    {
        try {
            return $response->json($service->runManual((int)$request->get('seiten', 2)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function show(Request $request, Response $response, MemberPriceService $service)
    {
        $vid = (int)$request->get('variationId', 0);
        if ($vid <= 0) {
            return $response->json(['error' => 'variationId fehlt'], 400);
        }
        try {
            return $response->json($service->diagnose($vid));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }
}
