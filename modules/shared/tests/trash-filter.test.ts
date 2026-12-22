import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
// @ts-expect-error Node's test runner loads TypeScript directly.
import { filterQuery } from '../../table/resources/js/filterQuery.ts';

test('trash clauses survive URL serialization without a value', () => {
    for (const clause of ['only_trashed', 'with_trashed', 'without_trashed']) {
        assert.deepEqual(filterQuery({ clause, value: null }), { clause, value: null });
    }
    assert.equal(filterQuery({ clause: 'contains', value: null }), null);
    assert.equal(filterQuery({ clause: 'contains', value: '' }), null);
    assert.deepEqual(filterQuery({ clause: 'equals', value: 0 }), { clause: 'equals', value: 0 });
    assert.deepEqual(filterQuery({ clause: 'is_false', value: null }), { clause: 'is_false', value: null });
});

test('both table entry points use the normal filters menu without view tabs, including empty results', () => {
    const entry = readFileSync(new URL('../../table/resources/js/Table.tsx', import.meta.url), 'utf8');
    assert.match(entry, /export \{ default \} from '\.\/TableComponent'/);
    const source = readFileSync(new URL('../../table/resources/js/TableComponent.tsx', import.meta.url), 'utf8');
    assert.match(source, /!resource.hasFilters && resource.emptyState/);
    assert.match(source, /<TableToolbar/);
    assert.doesNotMatch(source, /FilterLinks|filterLinks|trashFilter|Show active or trashed items/);
    assert.match(source, /resource.filters.filter\(\(filter\) => state.filters\[filter.attribute\]\?\.enabled\)/);
    const toolbar = readFileSync(new URL('../../table/resources/js/TableToolbar.tsx', import.meta.url), 'utf8');
    assert.match(toolbar, /<AddFilterDropdown state=\{table.state.filters\} filters=\{availableFilters\} onAdd=\{table.addFilter\}/);
    assert.match(toolbar, /const managed = new Set\(tabs.flatMap/);
    assert.match(toolbar, /resource.filters.filter\(\(filter\) => !managed.has\(filter.attribute\)\)/);
    const wrapper = readFileSync(new URL('../../table/resources/js/components/Table/inertia-table-wrapper.tsx', import.meta.url), 'utf8');
    assert.match(wrapper, /!resource.hasFilters/);
});
