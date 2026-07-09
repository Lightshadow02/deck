# Labels & Boards Ordering + Card Color Fix — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Manual drag & drop ordering of board labels (applied everywhere labels render), per-user drag & drop ordering of boards in the sidebar, and fix upstream #8131 (card update omitting `color` wipes it).

**Architecture:** Label order = new nullable `order` int column on `deck_labels`, written 0..n by a new `LabelService::reorder()`; all label lists sort "order first, NULLs last, then id/title". Board order = per-user JSON list of board ids in Deck's existing user-config system (no migration). Color fix = `OptionalNullableValue` pattern already used for `done` (absent → keep, explicit null/empty → clear).

**Tech Stack:** Nextcloud app PHP 8 (AppFramework, QueryBuilder migrations, PHPUnit), Vue 2.7 + Vuex 3, vue-smooth-dnd (already a dependency), Jest, webpack.

## Global Constraints

- Branch: all work lands on `feat/labels-boards-ordering` (based on `origin/main`). One commit per task, DCO trailer required on every commit: `Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>` plus `Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>`.
- PHP cannot run locally (no PHP binary, no Docker on this Windows box). PHP test steps mean: write the test, verify it by careful reading, it executes in upstream CI. JS tests DO run locally: `npx jest <file>` from the repo root.
- `npm run build` FAILS on Windows PowerShell (`NODE_ENV=` prefix). Always build via Git Bash: `cd /c/Users/Light-DESKTOP/Documents/GitHub/deck && NODE_ENV=production npx webpack --progress --config webpack.js`.
- Code style: PHP tabs + NC AppFramework conventions (match neighboring files exactly); JS/Vue must pass `npx eslint --ext .js,.vue src`.
- API changes are ADDITIVE only (new `order` field on label JSON, new reorder routes, new `boardOrder` config key). Never rename/remove existing fields — mobile/desktop clients depend on them.
- The deployed production instance (root@10.0.0.100, app dir `/var/www/html/custom_apps/deck` in container `nextcloud-app-1`, current local version `1.18.2.1`) is only touched in Task 8, atomically.

---

### Task 1: `order` column migration + Label entity field

**Files:**
- Create: `lib/Migration/Version11003Date20260709000000.php`
- Modify: `lib/Db/Label.php`
- Test: `tests/unit/Db/LabelTest.php` (create if absent)

**Interfaces:**
- Produces: `Label::getOrder(): ?int`, `Label::setOrder(?int)`, `order` key in label JSON (via `RelationalEntity::jsonSerialize()`, automatic for protected props).

- [ ] **Step 1: Write the migration** — mirror `lib/Migration/Version11002Date20260317170905.php` (the card color migration):

```php
<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);
namespace OCA\Deck\Migration;

use Closure;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version11003Date20260709000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options) {
		$schema = $schemaClosure();

		if ($schema->hasTable('deck_labels')) {
			$table = $schema->getTable('deck_labels');
			if (!$table->hasColumn('order')) {
				$table->addColumn('order', 'integer', [
					'notnull' => false,
					'default' => null,
				]);
			}
		}
		return $schema;
	}
}
```

- [ ] **Step 2: Add the field to the entity** — in `lib/Db/Label.php`: add to the class docblock `@method int|null getOrder()` and `@method void setOrder(?int $order)`; add `protected $order;` after `protected $lastModified;`; add `$this->addType('order', 'integer');` in the constructor after the `lastModified` line. (`Entity::setter` skips the type cast for null, so the property stays nullable.)

- [ ] **Step 3: Write the entity test** — if `tests/unit/Db/LabelTest.php` does not exist, create it (mirror the header style of `tests/unit/Db/AttachmentTest.php`); if it exists, add only the test method:

```php
<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Db;

class LabelTest extends \Test\TestCase {
	public function testJsonSerializeContainsOrder() {
		$label = new Label();
		$label->setId(1);
		$label->setTitle('Priority');
		$label->setColor('ff0000');
		$label->setBoardId(2);
		$this->assertArrayHasKey('order', $label->jsonSerialize());
		$this->assertNull($label->jsonSerialize()['order']);
		$label->setOrder(3);
		$this->assertSame(3, $label->jsonSerialize()['order']);
	}
}
```

- [ ] **Step 4: Cannot run PHP locally** — re-read the three files for typos/imports instead (migration class name must match filename exactly).

- [ ] **Step 5: Commit**

```bash
git add lib/Migration/Version11003Date20260709000000.php lib/Db/Label.php tests/unit/Db/LabelTest.php
git commit -m "feat(labels): add nullable order column and entity field" -m "Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>" -m "Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>"
```

---

### Task 2: Backend reorder — mapper sort, service, controllers, routes

**Files:**
- Modify: `lib/Db/LabelMapper.php:26-34` (findAll), `lib/Service/LabelService.php` (create + new reorder), `lib/Controller/LabelController.php`, `lib/Controller/LabelApiController.php`, `appinfo/routes.php:75-77,117-120`
- Test: `tests/unit/Service/LabelServiceTest.php` (extend)

**Interfaces:**
- Consumes: `Label::getOrder()/setOrder()` from Task 1.
- Produces: `LabelService::reorder(int $boardId, array $labelIds): array` (returns `Label[]` in new order); routes `PUT /boards/{boardId}/labels/reorder` (page, name `label#reorder`) and `PUT /api/v{apiVersion}/boards/{boardId}/labels/reorder` (name `label_api#reorder`); body param `labelIds` (int[]). `LabelMapper::findAll()` now returns labels sorted: order ASC NULLs last, then id.

- [ ] **Step 1: Sort in `LabelMapper::findAll`** — replace `return $this->findEntities($qb);` (line 33) with a PHP-side sort (portable across sqlite/mysql/pgsql NULL ordering, list is small and callers don't paginate):

```php
		$labels = $this->findEntities($qb);
		// manual order first (see LabelService::reorder), NULLs last, then id for stability
		usort($labels, static function (Label $a, Label $b): int {
			$aOrder = $a->getOrder();
			$bOrder = $b->getOrder();
			if ($aOrder !== null && $bOrder !== null && $aOrder !== $bOrder) {
				return $aOrder <=> $bOrder;
			}
			if (($aOrder === null) !== ($bOrder === null)) {
				return $aOrder === null ? 1 : -1;
			}
			return $a->getId() <=> $b->getId();
		});
		return $labels;
```

- [ ] **Step 2: New labels append to an existing manual order** — in `LabelService::create()`, after `$label->setBoardId($boardId);` (line 62) insert:

```php
		$existingLabels = $this->labelMapper->findAll($boardId);
		$maxOrder = null;
		foreach ($existingLabels as $existingLabel) {
			if ($existingLabel->getOrder() !== null) {
				$maxOrder = $maxOrder === null ? $existingLabel->getOrder() : max($maxOrder, $existingLabel->getOrder());
			}
		}
		if ($maxOrder !== null) {
			$label->setOrder($maxOrder + 1);
		}
```

- [ ] **Step 3: Add `LabelService::reorder()`** after `update()`:

```php
	/**
	 * Set the manual sort order of all labels of a board.
	 *
	 * @param int[] $labelIds every label id of the board, in the wanted order
	 * @return Label[] the board labels in their new order
	 * @throws BadRequestException
	 * @throws StatusException
	 * @throws \OCA\Deck\NoPermissionException
	 */
	public function reorder(int $boardId, array $labelIds): array {
		$this->permissionService->checkPermission(null, $boardId, Acl::PERMISSION_MANAGE);

		if ($this->boardService->isArchived(null, $boardId)) {
			throw new StatusException('Operation not allowed. This board is archived.');
		}

		$byId = [];
		foreach ($this->labelMapper->findAll($boardId) as $label) {
			$byId[$label->getId()] = $label;
		}

		$labelIds = array_values(array_unique(array_map('intval', $labelIds)));
		foreach ($labelIds as $labelId) {
			if (!isset($byId[$labelId])) {
				throw new BadRequestException('Label ' . $labelId . ' does not belong to board ' . $boardId);
			}
		}
		if (count($labelIds) !== count($byId)) {
			throw new BadRequestException('The ordered list must contain every label of the board exactly once');
		}

		foreach ($labelIds as $position => $labelId) {
			$label = $byId[$labelId];
			if ($label->getOrder() !== $position) {
				$label->setOrder($position);
				$this->labelMapper->update($label);
			}
		}
		$this->changeHelper->boardChanged($boardId);

		return $this->labelMapper->findAll($boardId);
	}
```

- [ ] **Step 4: Controllers** — `LabelController` add (mirror existing methods):

```php
	#[NoAdminRequired]
	public function reorder(int $boardId, array $labelIds): array {
		return $this->labelService->reorder($boardId, $labelIds);
	}
```

Open `lib/Controller/LabelApiController.php`, mirror its existing method style (DataResponse + status constants) exactly:

```php
	#[NoAdminRequired]
	public function reorder(int $boardId, array $labelIds): DataResponse {
		$labels = $this->labelService->reorder($boardId, $labelIds);
		return new DataResponse($labels, HTTP::STATUS_OK);
	}
```

(Use the same `Http`/`HTTP` alias the file already imports; adjust attribute style to match its other methods.)

- [ ] **Step 5 (bis): Preserve manual order when a board is cloned** — open `lib/Service/BoardService.php` and locate the label-cloning loop inside the board clone flow (search for `$this->labelMapper->findAll` around lines 757 and 803; the loop creates a new `Label` per source label before inserting it into the new board). Inside that loop, right before the insert/create of the new label, add `$newLabel->setOrder($label->getOrder());` (adapt the two variable names to the loop's actual ones). If the clone flow creates labels through `LabelService::create()` instead of a mapper insert, add a `$this->labelMapper->update($created->setOrder($label->getOrder()) ?? $created);` equivalent — i.e. explicitly copy the source label's `order` onto the created label and persist it.

- [ ] **Step 5: Routes** — `appinfo/routes.php`: after `label#delete` (line 77) add:

```php
		['name' => 'label#reorder', 'url' => '/boards/{boardId}/labels/reorder', 'verb' => 'PUT'],
```

After `label_api#delete` (line 120) add:

```php
		['name' => 'label_api#reorder', 'url' => '/api/v{apiVersion}/boards/{boardId}/labels/reorder', 'verb' => 'PUT'],
```

- [ ] **Step 6: Extend `tests/unit/Service/LabelServiceTest.php`** — open the file first and reuse its existing `setUp()` mock properties (LabelMapper, PermissionService, BoardService, ChangeHelper, LabelServiceValidator — align property names with the file). Add:

```php
	public function testReorder() {
		$labelA = new Label();
		$labelA->setId(1);
		$labelB = new Label();
		$labelB->setId(2);
		$this->permissionService->expects($this->once())->method('checkPermission');
		$this->boardService->expects($this->once())->method('isArchived')->willReturn(false);
		$this->labelMapper->expects($this->exactly(2))->method('findAll')->with(123)->willReturn([$labelA, $labelB]);
		$this->labelMapper->expects($this->exactly(2))->method('update');
		$this->labelService->reorder(123, [2, 1]);
		// the ordered list [2, 1] puts label 2 at position 0 and label 1 at position 1
		$this->assertSame(0, $labelB->getOrder());
		$this->assertSame(1, $labelA->getOrder());
	}

	public function testReorderRejectsForeignLabel() {
		$labelA = new Label();
		$labelA->setId(1);
		$this->boardService->expects($this->once())->method('isArchived')->willReturn(false);
		$this->labelMapper->expects($this->once())->method('findAll')->with(123)->willReturn([$labelA]);
		$this->expectException(\OCA\Deck\BadRequestException::class);
		$this->labelService->reorder(123, [99]);
	}
```

- [ ] **Step 7: Commit**

```bash
git add lib/Db/LabelMapper.php lib/Service/LabelService.php lib/Controller/LabelController.php lib/Controller/LabelApiController.php appinfo/routes.php tests/unit/Service/LabelServiceTest.php
git commit -m "feat(labels): manual reorder endpoint and ordered label listings" -m "Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>" -m "Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>"
```

---

### Task 3: Frontend label ordering (helper + DnD in tags tab + everywhere labels render)

**Files:**
- Create: `src/helpers/labelSort.js`, `src/helpers/labelSort.spec.js`
- Modify: `src/services/BoardApi.js` (after `updateLabel`, ~line 307), `src/store/main.js` (label mutators ~line 276 / label actions ~line 495), `src/components/board/TagsTabSidebar.vue`, `src/components/cards/CardItem.vue:160-162`, `src/components/card/TagSelector.vue:67-74`

**Interfaces:**
- Consumes: `PUT /boards/{boardId}/labels/reorder` with body `{ labelIds: int[] }` → returns `Label[]` (Task 2).
- Produces: `sortLabels(labels)` helper; Vuex action `reorderLabelsOfCurrentBoard(labelIds: number[])`; mutation `setLabelsOfCurrentBoard(labels)`.

- [ ] **Step 1: Write the failing Jest test** `src/helpers/labelSort.spec.js`:

```js
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { sortLabels } from './labelSort.js'

describe('sortLabels', () => {
	it('sorts by manual order when present', () => {
		const labels = [
			{ id: 1, title: 'B', order: 2 },
			{ id: 2, title: 'A', order: 0 },
			{ id: 3, title: 'C', order: 1 },
		]
		expect(sortLabels(labels).map(l => l.id)).toEqual([2, 3, 1])
	})

	it('falls back to alphabetical when no order is set', () => {
		const labels = [
			{ id: 1, title: 'Zebra' },
			{ id: 2, title: 'alpha', order: null },
		]
		expect(sortLabels(labels).map(l => l.id)).toEqual([2, 1])
	})

	it('puts ordered labels before unordered ones', () => {
		const labels = [
			{ id: 1, title: 'AAA', order: null },
			{ id: 2, title: 'ZZZ', order: 0 },
		]
		expect(sortLabels(labels).map(l => l.id)).toEqual([2, 1])
	})

	it('does not mutate the input array', () => {
		const labels = [{ id: 1, title: 'b' }, { id: 2, title: 'a' }]
		sortLabels(labels)
		expect(labels.map(l => l.id)).toEqual([1, 2])
	})
})
```

- [ ] **Step 2: Run it, expect failure** — `npx jest src/helpers/labelSort.spec.js` → FAIL (module not found).

- [ ] **Step 3: Implement `src/helpers/labelSort.js`**:

```js
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Sort labels by their manual order (see LabelService::reorder), unordered
 * labels last (alphabetically), matching the backend sorting.
 *
 * @param {Array} labels array of label objects ({ id, title, order? })
 * @return {Array} new sorted array
 */
export function sortLabels(labels) {
	return [...labels].sort((a, b) => {
		const orderA = a.order ?? null
		const orderB = b.order ?? null
		if (orderA !== null && orderB !== null && orderA !== orderB) {
			return orderA - orderB
		}
		if ((orderA === null) !== (orderB === null)) {
			return orderA === null ? 1 : -1
		}
		return (a.title ?? '').localeCompare(b.title ?? '')
	})
}
```

- [ ] **Step 4: Run the test, expect PASS** — `npx jest src/helpers/labelSort.spec.js`.

- [ ] **Step 5: API client + store** — `src/services/BoardApi.js` after `updateLabel` (mirror its promise style):

```js
	reorderLabels(boardId, labelIds) {
		return axios.put(this.url(`/boards/${boardId}/labels/reorder`), { labelIds })
			.then(
				(response) => {
					return Promise.resolve(response.data)
				},
				(err) => {
					return Promise.reject(err)
				},
			)
			.catch((err) => {
				return Promise.reject(err)
			})
	}
```

`src/store/main.js` — add mutation after `addLabelToCurrentBoard` (line 278):

```js
		setLabelsOfCurrentBoard(state, labels) {
			state.currentBoard.labels = labels
		},
```

Add action after `addLabelToCurrentBoard` action (line 501):

```js
		async reorderLabelsOfCurrentBoard({ commit, state }, labelIds) {
			const labels = await apiClient.reorderLabels(state.currentBoard.id, labelIds)
			commit('setLabelsOfCurrentBoard', labels)
		},
```

- [ ] **Step 6: DnD in `TagsTabSidebar.vue`** — import `{ Container, Draggable }` from `'vue-smooth-dnd'` and `{ sortLabels }` from `'../../helpers/labelSort.js'`; register both components. Replace the `labelsSorted` computed (lines 141-143) with:

```js
		labelsSorted() {
			return sortLabels(this.labels)
		},
```

Template: single markup path — the Container is always rendered and dragging is disabled for read-only users via an impossible drag-handle selector (the existing `<li v-for="label in labelsSorted">` block at lines 8-54 moves INSIDE the Draggable unchanged; the add-label `<li>` and the add button stay OUTSIDE the Container, below it):

```html
		<ul class="labels">
			<Container lock-axis="y"
				tag="div"
				:drag-handle-selector="canManage && !isArchived ? null : '.__nodrag__'"
				@drop="onDropLabel">
				<Draggable v-for="label in labelsSorted" :key="label.id">
					<li :class="{editing: (editingLabelId === label.id)}">
						<!-- existing edit/view template content from lines 9-53, unchanged -->
					</li>
				</Draggable>
			</Container>
			<!-- existing add-label li (v-if="addLabel") + "Add a new tag" button stay here, unchanged -->
		</ul>
```

Add method:

```js
		onDropLabel({ removedIndex, addedIndex }) {
			if (removedIndex === null || addedIndex === null || removedIndex === addedIndex) {
				return
			}
			const ordered = [...this.labelsSorted]
			const [moved] = ordered.splice(removedIndex, 1)
			ordered.splice(addedIndex, 0, moved)
			this.$store.dispatch('reorderLabelsOfCurrentBoard', ordered.map((label) => label.id))
		},
```

- [ ] **Step 7: Apply the shared sort in the two other render sites** — `src/components/cards/CardItem.vue`: import `{ sortLabels }` and replace lines 160-162 with `labelsSorted() { return sortLabels(this.card.labels) }`. `src/components/card/TagSelector.vue`: import `{ sortLabels }`, replace `labelsSorted` (lines 68-71) with `return sortLabels(this.labels).filter(label => this.card.labels.findIndex((l) => l.id === label.id) === -1)` and `assignedLabels` (72-74) with `return sortLabels(this.card.labels)`.

- [ ] **Step 8: Lint + full jest** — `npx eslint --ext .js,.vue src/helpers/labelSort.js src/helpers/labelSort.spec.js src/services/BoardApi.js src/store/main.js src/components/board/TagsTabSidebar.vue src/components/cards/CardItem.vue src/components/card/TagSelector.vue` → clean; `npx jest` → all pass.

- [ ] **Step 9: Commit**

```bash
git add src/helpers/labelSort.js src/helpers/labelSort.spec.js src/services/BoardApi.js src/store/main.js src/components/board/TagsTabSidebar.vue src/components/cards/CardItem.vue src/components/card/TagSelector.vue
git commit -m "feat(labels): drag and drop manual ordering in the board sidebar" -m "Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>" -m "Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>"
```

---

### Task 4: Backend per-user `boardOrder` config

**Files:**
- Modify: `lib/Service/ConfigService.php` (getAll line 52-56, get switch line 70, set switch line 158)
- Test: `tests/unit/Service/ConfigServiceTest.php` (extend if present, else create with minimal harness mirroring another service test)

**Interfaces:**
- Produces: user config key `boardOrder` (int[] of board ids) readable via initial-state `config` (through `getAll()`) and writable via existing `POST /api/v1.0/config/{key}` OCS route (goes through `ConfigService::set`). No new route.

- [ ] **Step 1: getAll** — in the `$data` array (lines 52-56) add `'boardOrder' => $this->getBoardOrder(),` after `'cardIdBadge' => ...`.

- [ ] **Step 2: get + private helper** — add a `case 'boardOrder': return $this->getBoardOrder();` to the `get()` switch, and the private method at the end of the class:

```php
	/** @return int[] */
	private function getBoardOrder(): array {
		$userId = $this->getUserId();
		if ($userId === null) {
			return [];
		}
		$value = $this->config->getUserValue($userId, Application::APP_ID, 'boardOrder', '[]');
		$decoded = json_decode($value, true);
		if (!is_array($decoded)) {
			return [];
		}
		return array_values(array_map('intval', array_filter($decoded, 'is_numeric')));
	}
```

- [ ] **Step 3: set** — add to the `set()` switch before the `case 'board':` entry:

```php
			case 'boardOrder':
				if (!is_array($value)) {
					throw new BadRequestException('boardOrder must be a list of board ids');
				}
				$ids = array_values(array_map('intval', array_filter($value, 'is_numeric')));
				$this->config->setUserValue($userId, Application::APP_ID, 'boardOrder', json_encode($ids));
				$result = $ids;
				break;
```

- [ ] **Step 4: Test** — check whether `tests/unit/Service/ConfigServiceTest.php` exists; extend or create it with (mock `IConfig` + `IGroupManager`, mirror constructor):

```php
	public function testBoardOrderRoundTrip() {
		$this->config->expects($this->once())
			->method('setUserValue')
			->with('admin', 'deck', 'boardOrder', '[4,2,9]');
		$result = $this->configService->set('boardOrder', [4, '2', 9.0]);
		$this->assertSame([4, 2, 9], $result);
	}

	public function testBoardOrderRejectsNonArray() {
		$this->expectException(\OCA\Deck\BadRequestException::class);
		$this->configService->set('boardOrder', 'not-a-list');
	}
```

(Adapt the mocked user id to how the existing test file resolves `getUserId()` — it goes through `IUserSession` via `\OCP\Server::get`, so reuse whatever the existing tests already do for `set('cardDetailsInModal', ...)`; if no test file exists and the session mock is impractical, keep only `testBoardOrderRejectsNonArray` plus a `getBoardOrder` decode test through `getAll()`.)

- [ ] **Step 5: Commit**

```bash
git add lib/Service/ConfigService.php tests/unit/Service/ConfigServiceTest.php
git commit -m "feat(boards): per-user boardOrder config value" -m "Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>" -m "Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>"
```

---

### Task 5: Frontend board ordering (helper + DnD in sidebar)

**Files:**
- Create: `src/helpers/boardSort.js`, `src/helpers/boardSort.spec.js`
- Modify: `src/components/navigation/AppNavigationBoardCategory.vue`, `src/components/navigation/AppNavigation.vue:17-27`

**Interfaces:**
- Consumes: Vuex getter `config('boardOrder')` (already generic, fed by Task 4 via initial state) and existing action `setConfig({ boardOrder: ids })` (already generic: POSTs each key to `/config/{key}`, commits `SET_CONFIG`).
- Produces: `sortBoards(boards, order)` helper; `sortable` prop on `AppNavigationBoardCategory`.

- [ ] **Step 1: Failing test** `src/helpers/boardSort.spec.js`:

```js
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { sortBoards } from './boardSort.js'

describe('sortBoards', () => {
	it('sorts alphabetically without a custom order', () => {
		const boards = [{ id: 1, title: 'Zebra' }, { id: 2, title: 'Alpha' }]
		expect(sortBoards(boards, null).map(b => b.id)).toEqual([2, 1])
	})

	it('applies the custom order first', () => {
		const boards = [{ id: 1, title: 'Alpha' }, { id: 2, title: 'Beta' }, { id: 3, title: 'Gamma' }]
		expect(sortBoards(boards, [3, 1]).map(b => b.id)).toEqual([3, 1, 2])
	})

	it('appends unknown boards alphabetically after ordered ones', () => {
		const boards = [{ id: 5, title: 'Zzz' }, { id: 6, title: 'Aaa' }, { id: 7, title: 'Mmm' }]
		expect(sortBoards(boards, [7]).map(b => b.id)).toEqual([7, 6, 5])
	})

	it('ignores ids of removed boards', () => {
		const boards = [{ id: 1, title: 'B' }, { id: 2, title: 'A' }]
		expect(sortBoards(boards, [999, 2]).map(b => b.id)).toEqual([2, 1])
	})
})
```

- [ ] **Step 2: Run, expect FAIL** — `npx jest src/helpers/boardSort.spec.js`.

- [ ] **Step 3: Implement `src/helpers/boardSort.js`**:

```js
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Sort boards by the user defined order (list of board ids), boards not in
 * the list come last, alphabetically.
 *
 * @param {Array} boards array of board objects ({ id, title })
 * @param {Array|null} order ordered list of board ids or null
 * @return {Array} new sorted array
 */
export function sortBoards(boards, order) {
	const position = new Map((order ?? []).map((id, index) => [id, index]))
	return [...boards].sort((a, b) => {
		const positionA = position.has(a.id) ? position.get(a.id) : Number.POSITIVE_INFINITY
		const positionB = position.has(b.id) ? position.get(b.id) : Number.POSITIVE_INFINITY
		if (positionA !== positionB) {
			return positionA - positionB
		}
		return a.title.localeCompare(b.title)
	})
}
```

- [ ] **Step 4: Run, expect PASS** — `npx jest src/helpers/boardSort.spec.js`.

- [ ] **Step 5: Component** — `AppNavigationBoardCategory.vue`: add prop `sortable: { type: Boolean, default: false }`; import `{ Container, Draggable }` from `'vue-smooth-dnd'`, `{ sortBoards }` from `'../../helpers/boardSort.js'`; register components. Replace `boardsSorted` (lines 65-67):

```js
		boardsSorted() {
			return sortBoards(this.boards, this.sortable ? this.$store.getters.config('boardOrder') : null)
		},
```

Template (lines 6-16) — render draggable rows when sortable:

```html
	<NcAppNavigationItem v-if="boards.length > 0"
		:name="text"
		:to="to"
		:exact="true"
		:allow-collapse="collapsible"
		:open="opened">
		<Container v-if="sortable"
			lock-axis="y"
			tag="div"
			@drop="onDropBoard">
			<Draggable v-for="board in boardsSorted" :key="board.id">
				<AppNavigationBoard :board="board" />
			</Draggable>
		</Container>
		<template v-else>
			<AppNavigationBoard v-for="board in boardsSorted" :key="board.id" :board="board" />
		</template>
		<template #icon>
			<slot name="icon" />
		</template>
	</NcAppNavigationItem>
```

Method:

```js
		onDropBoard({ removedIndex, addedIndex }) {
			if (removedIndex === null || addedIndex === null || removedIndex === addedIndex) {
				return
			}
			const ordered = [...this.boardsSorted]
			const [moved] = ordered.splice(removedIndex, 1)
			ordered.splice(addedIndex, 0, moved)
			this.$store.dispatch('setConfig', { boardOrder: ordered.map((board) => board.id) })
		},
```

- [ ] **Step 6: Enable only on "All boards"** — `AppNavigation.vue` line 17-23, add `:sortable="true"` to the `deck-navigation-all` category (archived/shared stay alphabetical).

- [ ] **Step 7: Lint + jest** — `npx eslint --ext .js,.vue src/helpers/boardSort.js src/helpers/boardSort.spec.js src/components/navigation/AppNavigationBoardCategory.vue src/components/navigation/AppNavigation.vue` clean; `npx jest` all pass.

- [ ] **Step 8: Commit**

```bash
git add src/helpers/boardSort.js src/helpers/boardSort.spec.js src/components/navigation/AppNavigationBoardCategory.vue src/components/navigation/AppNavigation.vue
git commit -m "feat(boards): per-user drag and drop ordering in the navigation" -m "Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>" -m "Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>"
```

---

### Task 6: Fix #8131 — card update must not clear an omitted color

**Files:**
- Modify: `lib/Service/CardService.php:249,292`, `lib/Controller/CardController.php:67-72`, `lib/Controller/CardApiController.php:91-95`, `lib/Controller/CardOcsController.php` (update method, service call at line 146-159)
- Test: `tests/unit/Service/CardServiceTest.php` (extend; update existing `update()` call sites in that file)

**Interfaces:**
- Produces: `CardService::update(..., ?OptionalNullableValue $color = null)` — `null` = keep current color, `OptionalNullableValue(null|'')` = clear, `OptionalNullableValue('a1b2c3')` = set. Mirrors the existing `done` handling exactly (`OCA\Deck\Model\OptionalNullableValue`, already imported in all four files for `done`).

- [ ] **Step 1: Service** — `lib/Service/CardService.php` line 249: change parameter `?string $color = null` → `?OptionalNullableValue $color = null`. Replace line 292 `$card->setColor($color);` with:

```php
		if ($color !== null) {
			$colorValue = $color->getValue();
			$card->setColor($colorValue !== null && $colorValue !== '' ? (string)$colorValue : null);
		}
```

- [ ] **Step 2: Controllers** — in each of `CardController::update`, `CardApiController::update`, `CardOcsController::update`: remove `?string $color = null` from the signature and build the value like `done` does, immediately next to the existing `$done = ...` line:

```php
		$color = array_key_exists('color', $this->request->getParams())
			? new OptionalNullableValue($this->request->getParam('color', null))
			: null;
```

Keep passing `$color` to `cardService->update(...)` in the same position as before. (The remote-federation path in `CardOcsController` never forwarded color — leave it untouched.)

- [ ] **Step 3: Tests** — open `tests/unit/Service/CardServiceTest.php`; fix any existing `->update(...)` call that passes a string/null 13th `color` argument: `null` stays `null`, string `'ff0000'` becomes `new OptionalNullableValue('ff0000')`. Then duplicate the file's existing `testUpdate()` method THREE times (reusing its exact mock arrangement — mapper `find` returning the arranged `Card`, permission mocks, `update` returning the entity) with these deltas:

- `testUpdateKeepsColorWhenOmitted`: add `$card->setColor('ff0000');` to the arranged card, pass `null` as the color argument, final assert `$this->assertSame('ff0000', $actual->getColor());`
- `testUpdateClearsColorWhenNullProvided`: arranged card `$card->setColor('ff0000');`, pass `new OptionalNullableValue(null)`, assert `$this->assertNull($actual->getColor());`
- `testUpdateSetsColor`: arranged card without color, pass `new OptionalNullableValue('00ff00')`, assert `$this->assertSame('00ff00', $actual->getColor());`

(`$actual` = the return value of `$this->cardService->update(...)`, named however the existing test names it.)

- [ ] **Step 4: Grep for other callers** — `grep -rn "cardService->update(" lib/` must list only the three controllers. If anything else appears, update it the same way before committing.

- [ ] **Step 5: Commit**

```bash
git add lib/Service/CardService.php lib/Controller/CardController.php lib/Controller/CardApiController.php lib/Controller/CardOcsController.php tests/unit/Service/CardServiceTest.php
git commit -m "fix(cards): do not clear card color when update omits the field" -m "Fixes #8131" -m "Signed-off-by: HUGO LOUREIRO <149155946+Lightshadow02@users.noreply.github.com>" -m "Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>"
```

---

### Task 7: Full verification pass (local)

**Files:** none (verification only)

- [ ] **Step 1:** `npx jest` → every suite passes (AttachmentApi.spec.js exists only on the 1.18 branch — on this branch expect labelSort, boardSort suites).
- [ ] **Step 2:** `npx eslint --ext .js,.vue src` → no errors (warnings pre-existing elsewhere are acceptable; zero errors in touched files).
- [ ] **Step 3:** Production build via Git Bash: `NODE_ENV=production npx webpack --progress --config webpack.js` → "compiled with warnings" (size warnings only), exit code 0.
- [ ] **Step 4:** No commit — this task gates Task 8.

---

### Task 8: Backport + atomic deploy to the production instance

**Files:** branch `fix/attachment-ocs-routes-1.18` (cherry-picks), server `root@10.0.0.100`

**Interfaces:**
- Consumes: the 6 feature/fix commits from Tasks 1-6; existing deploy layout (`/root/deck-backup-20260709/`, container `nextcloud-app-1`, app at `/var/www/html/custom_apps/deck`, current version `1.18.2.1`).

- [ ] **Step 1:** `git checkout fix/attachment-ocs-routes-1.18 && git cherry-pick <task1>..<task6 commit shas>` — resolve conflicts if `main` diverged (expected clean or trivial; the 1.18 files matched main for all touched areas except keep an eye on `CardOcsController`).
- [ ] **Step 2:** Rebuild: `NODE_ENV=production npx webpack --progress --config webpack.js` (Git Bash; `npm ci` first if node_modules still holds main's tree — lockfiles differ between main and 1.18).
- [ ] **Step 3:** Refresh server backup: on the server `cp -a /root/deck-backup-20260709 /root/deck-backup-20260709-pre-1.18.2.2`.
- [ ] **Step 4:** Ship files: tar `js/ appinfo/routes.php lib/` (the whole lib/ tree that changed: `lib/Migration/Version11003Date20260709000000.php lib/Db/Label.php lib/Db/LabelMapper.php lib/Service/LabelService.php lib/Service/ConfigService.php lib/Service/CardService.php lib/Controller/LabelController.php lib/Controller/LabelApiController.php lib/Controller/CardController.php lib/Controller/CardApiController.php lib/Controller/CardOcsController.php`), scp to `/tmp`, `docker cp` each into `/var/www/html/custom_apps/deck/...`, `chown -R www-data:www-data` the copied paths.
- [ ] **Step 5: ATOMIC version bump** (single SSH command, no intermediate state — lesson from the 2026-07-09 outage):

```bash
ssh root@10.0.0.100 "docker exec nextcloud-app-1 sed -i 's|<version>1.18.2.1</version>|<version>1.18.2.2</version>|' /var/www/html/custom_apps/deck/appinfo/info.xml && docker exec -u www-data nextcloud-app-1 php occ upgrade && docker exec -u www-data nextcloud-app-1 php occ status"
```

Expected: `occ upgrade` updates deck to 1.18.2.2 and runs migration `Version11003...` (adds `order` to `oc_deck_labels`); status shows `needsDbUpgrade: false`.
- [ ] **Step 6:** Verify: `curl -s https://cloud.hloureiro.fr/login -o /dev/null -w '%{http_code}'` → 200; column check `SHOW COLUMNS FROM oc_deck_labels` includes `order`; no deck errors in `nextcloud.log`.
- [ ] **Step 7:** Hand the user the manual test script (labels drag, badges order, board drag per user, card color survives title edit via API).

---

### Task 9: Upstream PRs (three clean branches)

**Files:** git/GitHub only

- [ ] **Step 1:** `git checkout -b feat/label-manual-order origin/main && git cherry-pick <task1> <task2> <task3>` → push to fork → `gh pr create --repo nextcloud/deck` (title `feat: manual ordering for board labels`; body: summary, API addition note for `order` field + reorder route, test plan, template checklist).
- [ ] **Step 2:** `git checkout -b feat/user-board-order origin/main && git cherry-pick <task4> <task5>` → push → PR `feat: per-user board ordering in the navigation`.
- [ ] **Step 3:** `git checkout -b fix/card-color-clear-on-omit origin/main && git cherry-pick <task6>` → push → PR `fix: do not clear card color when update omits the field` with `Fixes #8131`.
- [ ] **Step 4:** Report the three PR URLs to the user.
