<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use S39Staffel\Services\TaktService;

class TaktController extends Controller
{
    /** GET /rest/s39staffel/takt  (Ersatz fuer Crons, ?nur=stand zeigt nur den Stand) */
    public function run(Request $request, Response $response, TaktService $takt)
    {
        try {
            if ((string)$request->get('nur', '') === 'stand') {
                return $response->json(['stand' => $takt->stand()]);
            }
            return $response->json($takt->takt());
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }
}
