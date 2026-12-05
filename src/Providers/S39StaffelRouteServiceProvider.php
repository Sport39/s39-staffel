<?php

namespace S39Staffel\Providers;

use Plenty\Plugin\RouteServiceProvider;
use Plenty\Plugin\Routing\Router;
use Plenty\Plugin\Routing\ApiRouter;

class S39StaffelRouteServiceProvider extends RouteServiceProvider
{
    public function map(Router $router, ApiRouter $api)
    {
        // Artikelbild-Proxy fuer die Druckvorschau (Canvas braucht ein Bild ohne CORS-Sperre).
        // Als REST-Route (/rest/s39staffel/img), damit sie nicht mit den Kategorie-Routen von IO kollidiert.
        $api->version(['v1'], ['namespace' => 'S39Staffel\Controllers'], function ($api) {
            $api->get('s39staffel/img', 'ImageController@show');
            $api->get('s39staffel/attach', 'OrderFileController@run');
            $api->get('s39staffel/staffel', 'StaffelController@run');
            $api->post('s39staffel/stash', 'StashController@store');
            $api->get('s39staffel/druckliste', 'PrintListController@run');
            $api->get('s39staffel/file', 'FileController@show');
            $api->post('s39staffel/angebot', 'AngebotController@notify');
            $api->post('s39staffel/druck', 'DruckController@store');
            $api->get('s39staffel/druck', 'DruckController@show');
            $api->get('s39staffel/mitgliederpreis', 'MemberPriceController@show');
            $api->get('s39staffel/mitgliederpreis/lauf', 'MemberPriceController@run');
            $api->get('s39staffel/punktspiel/vereine', 'PunktspielController@vereine');
            $api->get('s39staffel/punktspiel/konto', 'PunktspielController@konto');
            $api->get('s39staffel/punktspiel/start', 'PunktspielController@start');
            $api->get('s39staffel/punktspiel/lauf', 'PunktspielController@lauf');
            $api->get('s39staffel/punktspiel/aktion', 'PunktspielController@aktion');
            $api->get('s39staffel/punktspiel/rangliste', 'PunktspielController@rangliste');
            $api->get('s39staffel/punktspiel/verein', 'PunktspielController@verein');
            $api->get('s39staffel/punktspiel/auswertung', 'PunktspielController@auswertung');
            $api->post('s39staffel/punktspiel/auswertung/senden', 'PunktspielController@auswertungSenden');
            $api->post('s39staffel/punktspiel/profil', 'PunktspielController@profil');
            $api->post('s39staffel/punktspiel/ueberlassen', 'PunktspielController@ueberlassen');
            $api->post('s39staffel/punktspiel/auto', 'PunktspielController@auto');
            $api->post('s39staffel/punktspiel/wahl', 'PunktspielController@wahl');
            $api->post('s39staffel/punktspiel/tipp', 'PunktspielController@tipp');
            $api->get('s39staffel/punktspiel/verein/karte', 'PunktspielController@vereinKarte');
            $api->post('s39staffel/punktspiel/verein/einloesen', 'PunktspielController@vereinEinloesen');
            $api->post('s39staffel/punktspiel/verein/zurueck', 'PunktspielController@vereinZurueck');
            $api->get('s39staffel/takt', 'TaktController@run');
            $api->get('s39staffel/punktspiel/verwaltung', 'VerwaltungController@index');
            $api->get('s39staffel/punktspiel/verwaltung/darf', 'VerwaltungController@darf');
            $api->post('s39staffel/punktspiel/verwaltung/speichern', 'VerwaltungController@speichern');
            $api->post('s39staffel/punktspiel/verwaltung/loeschen', 'VerwaltungController@loeschen');
            $api->post('s39staffel/punktspiel/verwaltung/einstellung', 'VerwaltungController@einstellung');
            $api->post('s39staffel/punktspiel/verwaltung/vereinskonto', 'VerwaltungController@vereinskonto');
            $api->get('s39staffel/punktspiel/verwaltung/kunde', 'VerwaltungController@kunde');
            $api->post('s39staffel/punktspiel/verwaltung/buchen', 'VerwaltungController@buchen');
            $api->post('s39staffel/punktspiel/verwaltung/einchecken', 'VerwaltungController@einchecken');
            $api->get('s39staffel/punktspiel/verwaltung/auffaellig', 'VerwaltungController@auffaellig');
            $api->post('s39staffel/punktspiel/verwaltung/auffaellig', 'VerwaltungController@auffaellig');
            $api->get('s39staffel/punktspiel/verwaltung/auswertung', 'VerwaltungController@auswertung');
            $api->post('s39staffel/punktspiel/einchecken', 'VerwaltungController@selbst');
            $api->post('s39staffel/punktspiel/coupon', 'PunktspielController@coupon');
            $api->post('s39staffel/punktspiel/verwaltung/coupon', 'VerwaltungController@coupon');
            $api->post('s39staffel/punktspiel/testbuchung', 'PunktspielController@testbuchung');
            $api->post('s39staffel/punktspiel/einloesen', 'PunktspielController@einloesen');
            $api->post('s39staffel/punktspiel/einloesen/zurueck', 'PunktspielController@zurueck');
            $api->get('s39staffel/punktspiel/kampagne', 'PunktspielController@kampagne');
            $api->post('s39staffel/punktspiel/testkorrektur', 'PunktspielController@testkorrektur');
            $api->post('s39staffel/punktspiel/testaufraeumen', 'PunktspielController@testaufraeumen');
            $api->get('s39staffel/punktspiel', 'PunktspielController@show');
            $api->post('s39staffel/punktspiel', 'PunktspielController@store');
        });
    }
}
