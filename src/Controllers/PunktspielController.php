<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Plenty\Modules\Webshop\Contracts\ContactRepositoryContract;
use Plenty\Modules\Account\Contact\Models\Contact;
use S39Staffel\Services\PunktspielService;

/**
 * Punktspiel-Anmeldung mit Vereinswahl.
 * GET  /rest/s39staffel/punktspiel/vereine   Liste der Partnervereine [{id,name,img}] (oeffentlich)
 * GET  /rest/s39staffel/punktspiel           Status des angemeldeten Kunden
 * POST /rest/s39staffel/punktspiel           {verein: <Kategorie-ID>|"nicht", freitext, agb: 1}
 */
class PunktspielController extends Controller
{
    public function vereine(Request $request, Response $response, PunktspielService $service)
    {
        try {
            if ((string)$request->get('roh', '') === '1') {
                $list = $service->vereineRoh();
                return $response->json(['count' => count($list), 'vereine' => $list]);
            }
            $list = $service->vereine((string)$request->get('neu', '') === '1');
            return $response->json(['count' => count($list), 'vereine' => $list]);
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function show(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['angemeldetImShop' => false, 'modus' => $service->mode()]);
            }
            if ((string)$request->get('diag', '') === '1') {
                return $response->json($service->diag((int)$c->id));
            }
            return $response->json(array_merge(['angemeldetImShop' => true], $service->status((int)$c->id, (int)$c->classId)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['ok' => false, 'error' => 'Bitte zuerst anmelden.'], 401);
            }
            if ((string)$request->get('agb', '') !== '1') {
                return $response->json(['ok' => false, 'error' => 'Bitte die Teilnahmebedingungen bestätigen.'], 400);
            }
            $verein = (string)$request->get('verein', '');
            if ($verein === '') {
                return $response->json(['ok' => false, 'error' => 'Bitte einen Verein wählen.'], 400);
            }
            $out = $service->anmelden((int)$c->id, (int)$c->classId, $verein, (string)$request->get('freitext', ''));
            return $response->json($out, $out['ok'] ? 200 : 403);
        } catch (\Throwable $e) {
            return $response->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }
}
