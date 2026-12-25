/**
 * The load request the form sends, stored for PHP: `tests/Integration/NewGameLoadTest.php` posts the same file through
 * LAC into the loader. A change of the shape fails here and there.
 */
import { describe, expect, it } from 'vitest';
import stored from '../../../tests/Fixtures/NewGame/load-body.json';
import { catalog, json, newForm } from './testing/catalog';

describe('toLoadBody()', () => {
    it('is the stored request of the PHP test', () => {
        const offer = catalog();
        // Variation ids no other test uses, and a mode the installation seeds (1, team deathmatch).
        const variations = [
            { id: 901, name: 'Mines', values: ['', '-BM'].map((suffix) => ({ suffix, label: suffix })) },
            { id: 903, name: 'Lives', values: ['', '-L9'].map((suffix) => ({ suffix, label: suffix })) },
        ];
        const form = newForm({ ...offer, modes: [{ ...offer.modes[0]!, variations }] });
        form.setName(1, 'Alpha');
        form.setName(2, 'Příliš Žluťoučký');
        form.pickPlayer(3, { nickname: 'Reg', code: '9-TST01', rank: 300 });
        form.setName(5, 'Del#ta,{x}');
        form.setTeam(1, 0);
        form.setTeam(2, 2);
        form.setTeam(3, 0);
        form.setTeam(5, 2);
        form.update(1, { vip: true });
        form.update(2, { birthday: true });
        form.setTeamName(0, 'Červení');
        form.setVariation(901, '-BM');
        form.setVariation(903, '-L9');
        form.hideResults.value = true;
        form.music.value.value = '24';
        form.group.value = 1;
        form.tableId.value = 2;

        expect(json(form.toLoadBody('load'))).toEqual(stored);
    });
});
