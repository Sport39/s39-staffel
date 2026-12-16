<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use S39Staffel\Services\AvailabilityService;
use S39Staffel\Services\TaktService;

class TaktController extends Controller
{
    /** GET /rest/s39staffel/takt  (Ersatz fuer Crons, ?nur=stand zeigt nur den Stand, ?nur=lieferzeit den Pruefbericht) */
    public function run(Request $request, Response $response, TaktService $takt)
    {
        try {
            if ((string)$request->get('nur', '') === 'stand') {
                return $response->json(['stand' => $takt->stand()]);
            }
            if ((string)$request->get('nur', '') === 'lieferzeit' && (int)$request->get('probe', 0) > 0) {
                return $response->json(['probe' => pluginApp(AvailabilityService::class)->probe((int)$request->get('probe', 0))]);
            }
            if ((string)$request->get('nur', '') === 'lieferzeit') {
                return $response->json(['lieferzeit' => pluginApp(AvailabilityService::class)->pruefbericht()]);
            }
            return $response->json($takt->takt());
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }
}
