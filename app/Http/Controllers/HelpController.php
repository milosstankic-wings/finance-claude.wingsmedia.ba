<?php

namespace App\Http\Controllers;

use App\Domain\Access\Permissions as P;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Uputstvo jednostavnim riječima. Korisnik vidi samo module koje ima u meniju. */
class HelpController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $modules = [
            ['today', 'Danas', null, 'Prva strana. Pokazuje kako firma danas stoji s novcem.',
                ['Veliki broj je iznos koji firma danas smije potrošiti, a da kasnije ima za plate i račune.', 'Ispod vidiš šta danas treba platiti.', 'Ako piše da se iznos ne može potvrditi, najčešće fali bankovni izvod. Ubaci ga u Banke.']],
            [$user->can(P::DOCUMENTS_VIEW) ? 'documents.index' : 'invoices.index', 'Dobavljači', [P::DOCUMENTS_VIEW, P::INVOICES_VIEW], 'Računi koje nam šalju dobavljači, od prijema do plaćanja. Modul ima dvije kartice.', array_merge(
                $user->can(P::DOCUMENTS_VIEW) ? ['Kartica „Za provjeru“: ovdje ubacuješ nove račune. Prevuci PDF u okvir ili telefonom slikaj račun.', 'Otvori račun i uporedi ga s originalom: od koga je, broj, datum, do kad se plaća i iznos. Ako je neko polje prazno ili pogrešno, upiši tačno.', 'Klikni „Potvrdi zaglavlje“. Račun tada pređe na karticu „Za plaćanje“.'] : [],
                $user->can(P::INVOICES_VIEW) ? ['Kartica „Za plaćanje“: kome, koliko i do kad treba platiti.', 'Račun koji si ti provjerila ili provjerio mora odobriti neko drugi. To je zaštita od greške.', 'Aplikacija ništa ne plaća. Plaćanje se i dalje radi u banci.'] : [],
                ['Fakture koje mi pišemo kupcima ne unosiš. One same stižu iz PANTHEON-a.'])],
            ['banking.index', 'Banke', P::BANK_VIEW, 'Ovdje vidiš koliko para ima na računima i šta je stiglo ili otišlo.',
                ['Kod „Uvoz izvoda“ izaberi izvode iz banke i klikni „Uvezi“. Možeš izabrati više fajlova odjednom.', 'Ako isti izvod ubaciš dva puta, ništa se ne kvari. Aplikacija ga broji jednom.', 'Dugme „Uparivanje“ spaja uplatu s fakturom. Ako aplikacija nije sigurna, ponudi fakturu, a ti potvrdiš.', 'Ako izvod stoji „na provjeri“, nešto se ne slaže. Javi Milošu prije nego ga prihvatiš.', 'Kartica „Pazar radnji“ pokazuje koliko je koja radnja naplatila karticama i koliko je gotovine položeno u banku.']],
            ['receivables.index', 'Naplata', [P::RECEIVABLES_VIEW_ALL, P::RECEIVABLES_VIEW_ASSIGNED, P::INVOICES_VIEW], 'Spisak kupaca koji nama duguju.',
                ['Na vrhu je onaj ko najviše kasni.', 'Kad kupac kaže kad će platiti, to obećanje se upisuje pored fakture.', 'Kad uplata stigne na izvod i spoji se s fakturom, dug nestaje sa spiska.']],
            ['plan.index', 'Plan 13 sedmica', P::PLAN_VIEW, 'Pogled unaprijed: koliko ćemo para imati svake sedmice u naredna tri mjeseca.',
                ['Prilivi su novac koji očekujemo. Odlivi su novac koji treba platiti.', 'Kolona „Najniže raspoloživo“ pokazuje kad će biti najmanje para.', 'Plan se sam pravi od faktura, izvoda i fiksnih troškova.']],
            ['recurring.index', 'Fiksni troškovi', P::PLAN_VIEW, 'Troškovi koji se ponavljaju, na primjer kirija, struja ili rata.',
                ['Trošak se upiše jednom i aplikacija ga sama stavlja u plan za naredne mjesece.', 'Pod „Prijedlozi s izvoda“ su troškovi koje plaćamo skoro svaki mjesec. Ako je to fiksni trošak, klikni „Dodaj“. Ako nije, klikni „Nije fiksni trošak“.', 'Plate ne upisuješ. Aplikacija ih čita s bankovnog izvoda.']],
            ['purchasing.index', 'Nabavka', P::PURCHASING_VIEW, 'Roba koju naručujemo od dobavljača.',
                ['Vidiš šta je naručeno, šta je plaćeno unaprijed i šta još nije stiglo.', 'Simulator računa koliko bi neka narudžba ukupno koštala i imamo li para za nju. Ništa ne naručuje.']],
            ['inventory.index', 'Zalihe', P::INVENTORY_VIEW, 'Roba koju imamo na stanju.',
                ['Vidiš koliko čega ima, gdje se nalazi i šta dugo stoji neprodano.', 'Strana je prazna dok se ne uveze fajl sa stanjem robe.']],
            ['taxes.index', 'Porezi', P::TAX_VIEW, 'Koliko poreza treba platiti i do kad.',
                ['Iznos je procjena dok ga knjigovođa ne potvrdi.']],
            ['controls.index', 'Kontrole', P::CONTROLS_VIEW, 'Spisak stvari koje nisu u redu.',
                ['Aplikacija sama traži greške, na primjer kad fali izvod.', 'Uz svaku stavku piše zašto je tu i gdje se rješava. Kad je spisak prazan, sve je u redu.']],
            ['settings.index', 'Postavke', null, 'Tvoj nalog.',
                ['Ovdje mijenjaš lozinku.', 'Ovdje uključuješ i MFA. To znači da pri prijavi, pored lozinke, upišeš i broj s telefona. Tako niko drugi ne može ući.']],
        ];
        return view('help.index', ['modules' => array_values(array_filter($modules,
            fn ($m) => $m[2] === null || (is_array($m[2]) ? $user->canAny($m[2]) : $user->can($m[2])))),
            'canImport' => $user->can(P::BANK_IMPORT), 'canUpload' => $user->can(P::DOCUMENTS_UPLOAD)]);
    }
}
