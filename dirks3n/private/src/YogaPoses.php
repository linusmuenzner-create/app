<?php
declare(strict_types=1);

/**
 * Yoga-Posen von dirks3n – eigene Strichfiguren (keine fremden Bilder).
 *
 * Figur = Gelenkpunkte in einem 100×100-Feld (Boden bei y = 90, Blick nach rechts):
 *   h Kopf, n Schulter/Hals, p Becken, a1/a2 Arm (nah/fern: [Ellbogen, Hand]), l1/l2 Bein (nah/fern: [Knie, Fuß]).
 *   Optional: wall = x-Position einer Wand, front = Ansicht von vorn.
 * Seitige Posen werden für die linke Seite gespiegelt.
 */
final class YogaPoses
{
    /** Ziel-Bereiche (für Fokus und Anzeige) */
    public const TARGETS = [
        'hamstrings' => 'Beinbeuger', 'hip_flexors' => 'Hüftbeuger', 'hips' => 'Hüfte & Gesäß', 'adductors' => 'Leiste',
        'calves' => 'Waden', 'ankles' => 'Sprunggelenke', 'lower_back' => 'Unterer Rücken', 'spine' => 'Wirbelsäule',
        'quads' => 'Oberschenkel vorn', 'shoulders' => 'Schultern', 'core' => 'Rumpf', 'balance' => 'Gleichgewicht', 'breath' => 'Atmung',
    ];

    /**
     * key => [Name, Position, seitig, Haltezeit (s), Ziele, dynamisch, Anleitung, Erleichterung, Figur]
     * Position: stand | kneel | prone | seated | supine
     */
    public const POSES = [
        'breath' => ['Ruhige Atmung im Sitzen', 'seated', false, 60, ['breath'], false,
            'Aufrecht im Schneidersitz sitzen, Hände auf den Knien. 4 Sekunden ein-, 6 Sekunden ausatmen. Schultern locker.',
            'Auf ein Kissen oder eine gefaltete Decke setzen, damit die Knie tiefer als die Hüfte sind.',
            ['h' => [50, 49], 'n' => [50, 57], 'p' => [50, 84], 'a1' => [[57, 70], [65, 80]], 'a2' => [[44, 70], [37, 80]], 'l1' => [[67, 83], [55, 88]], 'l2' => [[34, 83], [46, 88]], 'front' => true]],
        'mountain' => ['Berghaltung', 'stand', false, 30, ['balance', 'breath'], false,
            'Hüftbreit stehen, Gewicht gleichmäßig auf beiden Füßen. Scheitel nach oben ziehen, Schultern sinken lassen, ruhig atmen.',
            'Mit dem Rücken an eine Wand stellen, wenn du unsicher stehst.',
            ['h' => [50, 13], 'n' => [50, 21], 'p' => [50, 48], 'a1' => [[52, 34], [53, 47]], 'a2' => [[48, 34], [47, 47]], 'l1' => [[51, 69], [51, 90]], 'l2' => [[49, 69], [49, 90]]]],
        'cat_cow' => ['Katze-Kuh', 'kneel', false, 60, ['spine', 'lower_back'], true,
            'Vierfüßlerstand: Hände unter den Schultern, Knie unter der Hüfte. Einatmen: Bauch sinkt, Blick nach vorn. Ausatmen: Rücken rund, Kinn zur Brust. Im Atemrhythmus wechseln.',
            'Decke unter die Knie legen; die Bewegung klein halten.',
            ['h' => [72, 60], 'n' => [64, 66], 'p' => [38, 70], 'a1' => [[64, 78], [64, 90]], 'a2' => [[62, 78], [62, 90]], 'l1' => [[38, 90], [17, 90]], 'l2' => [[36, 90], [15, 90]]]],
        'childs' => ['Kindhaltung', 'kneel', false, 60, ['lower_back', 'hips', 'breath'], false,
            'Aus dem Vierfüßlerstand das Gesäß Richtung Fersen sinken lassen, Arme lang nach vorn, Stirn ablegen. In den unteren Rücken atmen.',
            'Knie weiter öffnen oder ein Kissen zwischen Gesäß und Fersen legen.',
            ['h' => [66, 85], 'n' => [58, 83], 'p' => [34, 80], 'a1' => [[71, 88], [85, 89]], 'a2' => [[70, 87], [84, 88]], 'l1' => [[52, 90], [32, 90]], 'l2' => [[50, 89], [30, 89]]]],
        'down_dog' => ['Herabschauender Hund', 'stand', false, 45, ['hamstrings', 'calves', 'shoulders'], false,
            'Hände schulterbreit, Füße hüftbreit, Gesäß nach hinten oben schieben. Rücken lang, Fersen Richtung Boden – sie müssen ihn nicht berühren.',
            'Knie deutlich beugen, damit der Rücken gerade bleibt. Abwechselnd ein Knie beugen („Radfahren“).',
            ['h' => [72, 73], 'n' => [68, 65], 'p' => [50, 47], 'a1' => [[74, 77], [80, 90]], 'a2' => [[72, 77], [78, 90]], 'l1' => [[39, 68], [27, 90]], 'l2' => [[37, 68], [25, 90]]]],
        'low_lunge' => ['Tiefer Ausfallschritt', 'kneel', true, 45, ['hip_flexors', 'quads'], false,
            'Vorderes Knie über der Ferse, hinteres Knie am Boden. Becken nach vorn unten sinken lassen, Gesäß leicht anspannen, Arme nach oben.',
            'Decke unter das hintere Knie, Hände auf dem vorderen Oberschenkel lassen.',
            ['h' => [51, 39], 'n' => [50, 47], 'p' => [48, 73], 'a1' => [[52, 34], [54, 21]], 'a2' => [[50, 34], [52, 21]], 'l1' => [[66, 71], [67, 90]], 'l2' => [[30, 90], [12, 88]]]],
        'half_split' => ['Halber Spagat', 'kneel', true, 45, ['hamstrings', 'calves'], false,
            'Aus dem Ausfallschritt das Gesäß nach hinten über das hintere Knie schieben, vorderes Bein strecken, Zehen zu dir. Mit langem Rücken nach vorn neigen.',
            'Hände auf Bücher oder Blöcke stützen, vorderes Knie leicht gebeugt lassen.',
            ['h' => [72, 67], 'n' => [66, 63], 'p' => [42, 72], 'a1' => [[67, 76], [68, 90]], 'a2' => [[65, 76], [66, 90]], 'l1' => [[60, 80], [78, 88]], 'l2' => [[42, 90], [22, 90]]]],
        'lizard' => ['Eidechse', 'kneel', true, 45, ['hips', 'hip_flexors', 'adductors'], false,
            'Ausfallschritt, vorderer Fuß außerhalb der Hände. Unterarme ablegen oder auf den Händen bleiben, Becken sinken lassen.',
            'Auf den Händen bleiben und das hintere Knie ablegen.',
            ['h' => [80, 80], 'n' => [73, 81], 'p' => [48, 76], 'a1' => [[72, 90], [85, 90]], 'a2' => [[70, 89], [83, 89]], 'l1' => [[68, 72], [70, 90]], 'l2' => [[30, 90], [12, 89]]]],
        'pigeon' => ['Taube', 'seated', true, 60, ['hips', 'hip_flexors'], false,
            'Ein Bein angewinkelt vor dir, das andere lang nach hinten. Becken gerade ausrichten, aufrichten oder mit langem Rücken nach vorn sinken.',
            'Kissen unter die Hüfte der vorderen Seite. Oder stattdessen „Figur 4 im Liegen“.',
            ['h' => [49, 46], 'n' => [48, 54], 'p' => [46, 80], 'a1' => [[52, 68], [55, 86]], 'a2' => [[46, 68], [44, 86]], 'l1' => [[62, 86], [49, 89]], 'l2' => [[26, 88], [8, 90]]]],
        'figure4' => ['Figur 4 im Liegen', 'supine', true, 60, ['hips', 'lower_back'], false,
            'Rückenlage, Knöchel auf das gegenüberliegende Knie legen. Das untere Bein zu dir ziehen, bis du die Dehnung im Gesäß spürst.',
            'Den unteren Fuß am Boden lassen.',
            ['h' => [14, 84], 'n' => [22, 86], 'p' => [48, 86], 'a1' => [[38, 74], [51, 70]], 'a2' => [[36, 76], [50, 72]], 'l1' => [[62, 70], [52, 64]], 'l2' => [[54, 66], [70, 66]]]],
        'supine_hamstring' => ['Beinheben im Liegen', 'supine', true, 60, ['hamstrings', 'calves'], false,
            'Rückenlage, ein Bein gestreckt nach oben, mit den Händen (oder Gurt/Handtuch) am Oberschenkel halten. Das andere Bein liegt lang.',
            'Handtuch um den Fuß legen, oberes Knie leicht beugen.',
            ['h' => [14, 84], 'n' => [22, 86], 'p' => [48, 86], 'a1' => [[36, 72], [50, 62]], 'a2' => [[34, 74], [49, 64]], 'l1' => [[52, 66], [56, 46]], 'l2' => [[68, 88], [88, 88]]]],
        'forward_fold' => ['Vorbeuge im Stehen', 'stand', false, 45, ['hamstrings', 'lower_back'], false,
            'Hüftbreit stehen, aus der Hüfte nach vorn beugen, Oberkörper hängen lassen. Kopf locker, Knie leicht gebeugt.',
            'Knie stark beugen, Bauch auf die Oberschenkel legen.',
            ['h' => [56, 81], 'n' => [55, 73], 'p' => [47, 49], 'a1' => [[57, 82], [58, 90]], 'a2' => [[55, 82], [56, 90]], 'l1' => [[50, 70], [50, 90]], 'l2' => [[48, 70], [48, 90]]]],
        'seated_fold' => ['Sitzende Vorbeuge', 'seated', false, 60, ['hamstrings', 'lower_back', 'calves'], false,
            'Beine lang nach vorn, Zehen zu dir. Mit langem Rücken aus der Hüfte nach vorn neigen, Hände an Schienbeine oder Füße.',
            'Auf eine gefaltete Decke setzen und die Knie leicht beugen.',
            ['h' => [58, 72], 'n' => [52, 74], 'p' => [30, 86], 'a1' => [[60, 80], [68, 84]], 'a2' => [[59, 81], [67, 85]], 'l1' => [[50, 88], [70, 86]], 'l2' => [[50, 87], [70, 85]]]],
        'butterfly' => ['Schmetterling', 'seated', false, 60, ['adductors', 'hips'], false,
            'Fußsohlen zusammen, Knie fallen nach außen. Aufrecht sitzen, Füße mit den Händen halten, mit geradem Rücken leicht nach vorn.',
            'Kissen unter die Knie oder auf eine Decke setzen.',
            ['h' => [47, 52], 'n' => [46, 60], 'p' => [44, 86], 'a1' => [[52, 74], [55, 86]], 'a2' => [[50, 74], [53, 86]], 'l1' => [[60, 78], [55, 88]], 'l2' => [[58, 80], [53, 89]]]],
        'frog' => ['Frosch', 'kneel', false, 45, ['adductors', 'hips'], false,
            'Knie weit auseinander, Unterschenkel parallel, Füße nach außen gedreht. Auf die Unterarme gehen und das Becken langsam nach hinten schieben.',
            'Knie weniger weit öffnen und auf den Händen bleiben; weiche Unterlage.',
            ['h' => [71, 80], 'n' => [64, 80], 'p' => [40, 76], 'a1' => [[64, 90], [78, 90]], 'a2' => [[62, 89], [76, 89]], 'l1' => [[50, 90], [30, 88]], 'l2' => [[48, 89], [28, 87]]]],
        'wide_fold' => ['Grätsche mit Vorbeuge', 'stand', false, 45, ['adductors', 'hamstrings'], false,
            'Beine weit gegrätscht, Fußspitzen parallel. Aus der Hüfte nach vorn beugen, Hände zum Boden, Nacken locker.',
            'Hände auf einen Stuhl oder Blöcke stützen.',
            ['h' => [50, 72], 'n' => [50, 64], 'p' => [50, 48], 'a1' => [[54, 77], [56, 90]], 'a2' => [[46, 77], [44, 90]], 'l1' => [[66, 69], [77, 90]], 'l2' => [[34, 69], [23, 90]], 'front' => true]],
        'calf_wall' => ['Wadendehnung an der Wand', 'stand', true, 45, ['calves', 'ankles'], false,
            'Hände an die Wand, ein Bein nach hinten, Ferse fest am Boden, Bein gestreckt. Hüfte nach vorn schieben. Danach das hintere Knie leicht beugen (tiefe Wade).',
            'Kleinerer Schritt nach hinten.',
            ['h' => [71, 28], 'n' => [66, 34], 'p' => [52, 55], 'a1' => [[74, 37], [82, 32]], 'a2' => [[73, 38], [82, 34]], 'l1' => [[64, 72], [64, 90]], 'l2' => [[41, 72], [30, 90]], 'wall' => 83]],
        'heel_sit' => ['Zehensitz', 'kneel', false, 45, ['ankles', 'calves'], false,
            'Kniend, Zehen aufstellen und das Gesäß auf die Fersen setzen. Aufrecht sitzen, ruhig atmen – die Fußsohlen dehnen sich.',
            'Hände vor dir abstützen, um Gewicht abzugeben.',
            ['h' => [47, 38], 'n' => [46, 46], 'p' => [43, 72], 'a1' => [[50, 60], [58, 74]], 'a2' => [[48, 60], [56, 75]], 'l1' => [[62, 90], [42, 88]], 'l2' => [[60, 89], [40, 87]]]],
        'ankle_rock' => ['Knie zur Wand (Sprunggelenk)', 'kneel', true, 45, ['ankles', 'calves'], true,
            'Halbkniestand vor einer Wand. Vorderes Knie über die Zehen Richtung Wand schieben, Ferse bleibt am Boden. Langsam vor und zurück wippen.',
            'Näher an die Wand rücken.',
            ['h' => [53, 36], 'n' => [52, 44], 'p' => [50, 70], 'a1' => [[62, 56], [72, 70]], 'a2' => [[60, 57], [70, 71]], 'l1' => [[74, 74], [64, 90]], 'l2' => [[40, 90], [22, 89]], 'wall' => 86]],
        'bridge' => ['Brücke', 'supine', false, 40, ['hips', 'hip_flexors', 'core'], false,
            'Rückenlage, Füße hüftbreit aufstellen. Becken anheben, bis Knie, Hüfte und Schultern eine Linie bilden. Gesäß anspannen.',
            'Becken nur wenig anheben und nach ein paar Atemzügen ablegen.',
            ['h' => [14, 84], 'n' => [22, 86], 'p' => [44, 68], 'a1' => [[34, 89], [46, 90]], 'a2' => [[33, 88], [45, 89]], 'l1' => [[62, 62], [64, 88]], 'l2' => [[60, 63], [62, 89]]]],
        'sphinx' => ['Sphinx', 'prone', false, 45, ['lower_back', 'spine'], false,
            'Bauchlage, Ellbogen unter den Schultern, Unterarme am Boden. Brust sanft nach vorn oben, Schultern weg von den Ohren.',
            'Ellbogen etwas weiter nach vorn setzen.',
            ['h' => [78, 66], 'n' => [72, 74], 'p' => [48, 88], 'a1' => [[72, 90], [86, 90]], 'a2' => [[70, 89], [84, 89]], 'l1' => [[30, 90], [12, 90]], 'l2' => [[30, 89], [12, 89]]]],
        'cobra' => ['Kobra', 'prone', false, 30, ['lower_back', 'spine'], false,
            'Bauchlage, Hände unter den Schultern. Mit dem Rücken die Brust anheben, Arme leicht gebeugt, Becken bleibt am Boden.',
            'Nur so hoch, wie es angenehm ist – oder Sphinx machen.',
            ['h' => [78, 53], 'n' => [72, 61], 'p' => [48, 86], 'a1' => [[70, 75], [72, 90]], 'a2' => [[68, 75], [70, 90]], 'l1' => [[30, 89], [12, 90]], 'l2' => [[30, 88], [12, 89]]]],
        'supine_twist' => ['Liegende Drehung', 'supine', true, 60, ['spine', 'lower_back', 'hips'], false,
            'Rückenlage, Knie angewinkelt zur Seite sinken lassen, Arme seitlich ausbreiten, Blick zur Gegenseite. Beide Schultern bleiben unten.',
            'Kissen unter die Knie legen.',
            ['h' => [14, 84], 'n' => [22, 86], 'p' => [48, 86], 'a1' => [[24, 76], [26, 64]], 'a2' => [[20, 89], [10, 90]], 'l1' => [[60, 76], [70, 87]], 'l2' => [[58, 78], [68, 88]]]],
        'thread_needle' => ['Nadelöhr', 'kneel', true, 45, ['spine', 'shoulders'], false,
            'Vierfüßlerstand, einen Arm unter dem Körper zur Gegenseite durchschieben, Schulter und Schläfe ablegen. Der andere Arm stützt.',
            'Schulter nicht ganz ablegen, auf dem stützenden Unterarm bleiben.',
            ['h' => [66, 86], 'n' => [60, 82], 'p' => [38, 70], 'a1' => [[50, 89], [38, 90]], 'a2' => [[70, 80], [78, 90]], 'l1' => [[38, 90], [17, 90]], 'l2' => [[36, 90], [15, 90]]]],
        'happy_baby' => ['Glückliches Baby', 'supine', false, 45, ['hips', 'adductors', 'lower_back'], false,
            'Rückenlage, Knie Richtung Achseln ziehen, Unterschenkel senkrecht, Füße von außen greifen. Sanft hin und her wiegen.',
            'Kniekehlen statt Füße halten.',
            ['h' => [14, 84], 'n' => [22, 86], 'p' => [46, 86], 'a1' => [[30, 66], [38, 50]], 'a2' => [[29, 68], [37, 52]], 'l1' => [[36, 68], [38, 48]], 'l2' => [[38, 70], [40, 50]]]],
        'warrior2' => ['Krieger II', 'stand', true, 40, ['hips', 'quads', 'adductors'], false,
            'Weiter Stand, vorderes Knie über der Ferse beugen, hinteres Bein gestreckt. Arme waagerecht, Blick über die vordere Hand.',
            'Kleinerer Stand und weniger tief beugen.',
            ['h' => [48, 24], 'n' => [48, 32], 'p' => [48, 58], 'a1' => [[62, 32], [76, 32]], 'a2' => [[34, 32], [20, 32]], 'l1' => [[70, 68], [78, 90]], 'l2' => [[34, 74], [20, 90]], 'front' => true]],
        'triangle' => ['Dreieck', 'stand', true, 40, ['hamstrings', 'adductors', 'spine'], false,
            'Weiter Stand, beide Beine gestreckt. Oberkörper über das vordere Bein neigen, untere Hand ans Schienbein, obere Hand nach oben.',
            'Untere Hand auf einen Stuhl oder Block.',
            ['h' => [76, 35], 'n' => [70, 40], 'p' => [50, 52], 'a1' => [[72, 54], [74, 68]], 'a2' => [[68, 26], [66, 12]], 'l1' => [[66, 71], [78, 90]], 'l2' => [[35, 71], [22, 90]], 'front' => true]],
        'malasana' => ['Tiefe Hocke', 'stand', false, 45, ['hips', 'ankles', 'adductors'], false,
            'Füße etwas weiter als hüftbreit, tief in die Hocke sinken, Fersen möglichst am Boden. Ellbogen drücken die Knie sanft nach außen.',
            'Gefaltete Decke unter die Fersen oder ein Kissen unters Gesäß.',
            ['h' => [52, 46], 'n' => [50, 54], 'p' => [44, 80], 'a1' => [[62, 66], [57, 56]], 'a2' => [[60, 67], [56, 57]], 'l1' => [[66, 74], [54, 90]], 'l2' => [[64, 75], [52, 90]]]],
        'quad_stand' => ['Oberschenkeldehnung im Stehen', 'stand', true, 40, ['quads', 'hip_flexors', 'balance'], false,
            'Auf einem Bein stehen, den anderen Fuß zum Gesäß ziehen. Knie zeigen nach unten, Becken leicht nach vorn kippen.',
            'Mit einer Hand an der Wand oder Stuhllehne festhalten.',
            ['h' => [50, 13], 'n' => [50, 21], 'p' => [50, 48], 'a1' => [[44, 36], [40, 54]], 'a2' => [[62, 30], [74, 28]], 'l1' => [[50, 70], [40, 55]], 'l2' => [[50, 69], [50, 90]]]],
        'tree' => ['Baum', 'stand', true, 40, ['balance', 'ankles', 'hips'], false,
            'Auf einem Bein stehen, die andere Fußsohle an Wade oder Oberschenkel (nicht ans Knie). Hände vor der Brust oder über dem Kopf.',
            'Fuß am Knöchel abstellen, Zehen am Boden.',
            ['h' => [50, 13], 'n' => [50, 21], 'p' => [50, 48], 'a1' => [[60, 15], [51, 3]], 'a2' => [[40, 15], [49, 3]], 'l1' => [[66, 63], [52, 62]], 'l2' => [[50, 69], [50, 90]], 'front' => true]],
        'plank' => ['Brett', 'prone', false, 30, ['core', 'shoulders'], false,
            'Hände unter den Schultern, Körper eine gerade Linie von Kopf bis Ferse. Bauch und Gesäß anspannen, ruhig weiteratmen.',
            'Knie ablegen.',
            ['h' => [83, 63], 'n' => [76, 68], 'p' => [50, 76], 'a1' => [[76, 80], [76, 90]], 'a2' => [[74, 80], [74, 90]], 'l1' => [[32, 82], [14, 88]], 'l2' => [[31, 83], [13, 89]]]],
        'side_plank' => ['Seitstütz', 'prone', true, 25, ['core', 'shoulders'], false,
            'Auf einer Hand (oder dem Unterarm) und der Fußkante stützen, Becken hoch, Körper eine Linie. Obere Hand nach oben.',
            'Unteres Knie ablegen.',
            ['h' => [80, 53], 'n' => [74, 60], 'p' => [50, 72], 'a1' => [[74, 46], [74, 32]], 'a2' => [[74, 76], [74, 90]], 'l1' => [[32, 82], [14, 89]], 'l2' => [[31, 83], [13, 90]]]],
        'legs_wall' => ['Beine an der Wand', 'supine', false, 120, ['hamstrings', 'breath', 'lower_back'], false,
            'Gesäß nah an die Wand, Beine an der Wand nach oben legen, Arme locker zur Seite. Ruhig und tief atmen.',
            'Etwas weiter von der Wand weg rutschen, Knie leicht beugen.',
            ['h' => [22, 85], 'n' => [30, 87], 'p' => [56, 87], 'a1' => [[38, 88], [48, 89]], 'a2' => [[37, 89], [47, 90]], 'l1' => [[58, 67], [60, 47]], 'l2' => [[57, 67], [59, 47]], 'wall' => 63]],
        'leg_swings' => ['Beinpendel', 'stand', true, 30, ['hip_flexors', 'hamstrings'], true,
            'Seitlich an einer Wand festhalten, ein Bein locker vor und zurück schwingen, Oberkörper bleibt ruhig. Schwung langsam größer werden lassen.',
            'Kleinere Bewegung.',
            ['h' => [48, 13], 'n' => [48, 21], 'p' => [48, 48], 'a1' => [[40, 33], [31, 37]], 'a2' => [[56, 33], [62, 42]], 'l1' => [[62, 63], [74, 75]], 'l2' => [[48, 69], [48, 90]], 'wall' => 29]],
        'world_greatest' => ['Ausfallschritt mit Drehung', 'stand', true, 30, ['hip_flexors', 'hamstrings', 'spine'], true,
            'Großer Ausfallschritt, eine Hand innen neben den vorderen Fuß, den anderen Arm zur Decke aufdrehen. Langsam im Atemrhythmus auf- und zudrehen.',
            'Hinteres Knie ablegen.',
            ['h' => [72, 47], 'n' => [66, 52], 'p' => [48, 72], 'a1' => [[64, 70], [62, 90]], 'a2' => [[66, 38], [66, 24]], 'l1' => [[70, 70], [70, 90]], 'l2' => [[32, 80], [14, 90]]]],
        'savasana' => ['Endentspannung', 'supine', false, 180, ['breath'], false,
            'Flach auf dem Rücken liegen, Arme neben dem Körper, Handflächen nach oben. Augen schließen und den Körper schwer werden lassen.',
            'Kissen unter die Knie legen.',
            ['h' => [14, 86], 'n' => [22, 87], 'p' => [48, 87], 'a1' => [[34, 89], [46, 89]], 'a2' => [[33, 88], [45, 88]], 'l1' => [[68, 88], [88, 88]], 'l2' => [[68, 87], [88, 87]]]],
    ];

    /**
     * Zweite Stellung für Posen in Bewegung – die App wechselt fließend zwischen beiden Figuren (eigene Animation).
     * Statische Posen „atmen“ in der App sanft (Brustkorb hebt und senkt sich).
     */
    public const ALT = [
        'cat_cow' => ['h' => [70, 70], 'n' => [62, 60], 'p' => [38, 68], 'a1' => [[64, 76], [64, 90]], 'a2' => [[62, 76], [62, 90]], 'l1' => [[38, 90], [17, 90]], 'l2' => [[36, 90], [15, 90]]],
        'ankle_rock' => ['h' => [58, 36], 'n' => [57, 44], 'p' => [55, 70], 'a1' => [[67, 56], [77, 70]], 'a2' => [[65, 57], [75, 71]], 'l1' => [[81, 72], [64, 90]], 'l2' => [[42, 90], [22, 89]], 'wall' => 86],
        'leg_swings' => ['h' => [49, 13], 'n' => [49, 21], 'p' => [48, 48], 'a1' => [[40, 33], [31, 37]], 'a2' => [[56, 33], [62, 42]], 'l1' => [[40, 67], [30, 84]], 'l2' => [[48, 69], [48, 90]], 'wall' => 29],
        'world_greatest' => ['h' => [76, 55], 'n' => [68, 58], 'p' => [48, 72], 'a1' => [[64, 74], [62, 90]], 'a2' => [[65, 74], [60, 89]], 'l1' => [[70, 70], [70, 90]], 'l2' => [[32, 80], [14, 90]]],
    ];

    /**
     * Progressionen: je Familie von leicht nach schwer. Die nächste Stufe gilt als „frei“,
     * wenn du die vorige mindestens 3-mal gehalten hast (sichtbar in der Bibliothek).
     */
    public const PROGRESSIONS = [
        'Beinrückseite' => ['supine_hamstring', 'forward_fold', 'seated_fold', 'half_split'],
        'Hüftbeuger' => ['low_lunge', 'world_greatest', 'lizard'],
        'Hüfte' => ['figure4', 'pigeon', 'happy_baby'],
        'Leiste' => ['butterfly', 'wide_fold', 'frog'],
        'Rücken' => ['childs', 'sphinx', 'cobra', 'bridge'],
        'Wirbelsäule' => ['cat_cow', 'supine_twist', 'thread_needle', 'triangle'],
        'Sprunggelenk' => ['calf_wall', 'ankle_rock', 'heel_sit', 'malasana'],
        'Gleichgewicht' => ['mountain', 'tree', 'quad_stand', 'warrior2'],
        'Rumpf' => ['plank', 'side_plank'],
    ];

    /** Für die App (ohne Figur-Duplikate) */
    public static function all(): array
    {
        $out = [];
        foreach (self::POSES as $k => $p) {
            $out[$k] = ['key' => $k, 'name' => $p[0], 'position' => $p[1], 'sided' => $p[2], 'hold' => $p[3],
                'targets' => array_map(fn($t) => self::TARGETS[$t] ?? $t, $p[4]), 'target_keys' => $p[4], 'dynamic' => $p[5],
                'instruction' => $p[6], 'modification' => $p[7], 'figure' => $p[8], 'figure2' => self::ALT[$k] ?? null];
        }
        foreach (self::PROGRESSIONS as $fam => $chain) {
            foreach ($chain as $i => $k) {
                if (!isset($out[$k])) continue;
                $out[$k]['family'] = $fam;
                $out[$k]['step'] = $i + 1;
                $out[$k]['steps'] = count($chain);
                $out[$k]['easier'] = $chain[$i - 1] ?? null;
                $out[$k]['harder'] = $chain[$i + 1] ?? null;
            }
        }
        return $out;
    }
}
