// Filament's tables, adjusted where their markup falls short of WCAG 2.2 AA, then the grid of a multiple Media Field.
// ponytail: tied to Filament's table markup, with `tests/Browser/EntryListTest.php` and `tests/Browser/MenusTest.php` as its alarms: they fail once Filament changes the move buttons, the selection checkbox, a row's `wire:key` or the reorder focus. Each part goes once Filament covers it (#580). `tests/Browser/MediaGridTest.php` is the alarm of the grid, which reads the `x-sortable` directive, and of a table that arrives with a modal.
document.addEventListener('livewire:init', () => {
    // Filament keeps the move buttons out of the Tab order (filamentphp/filament#20713): a keyboard user without a screen reader could not move a row (WCAG 2.1.1). `kami.css` shows them.
    const reachMoveButtons = (root) => root.querySelectorAll('[data-table-reorder-direction][tabindex]').forEach((button) => button.removeAttribute('tabindex'))

    // Filament names a selection checkbox after the record's key, a ULID for an Entry or a Media item (WCAG 2.4.6): its own translated label, with the row's title or name in the key's place.
    const nameCheckboxes = (root) => root.querySelectorAll('.fi-ta-record-checkbox').forEach((checkbox) => {
        // The description too, on its own line: in a Media Field's modal it tells apart two items of one name.
        const cell = (column) => [...checkbox.closest('tr')?.querySelectorAll(`[wire\\:key$=".column.${column}"] :is(.fi-ta-text-item, .fi-ta-text-description)`) ?? []]
            .map((line) => line.textContent.trim()).join(', ')
        const title = cell('title') || cell('name')
        const label = checkbox.getAttribute('aria-label')

        if (title && label) {
            checkbox.setAttribute('aria-label', label.replace(checkbox.value, title))
        }
    })

    const adjust = (root) => {
        reachMoveButtons(root)
        nameCheckboxes(root)
    }

    // A page reached by `wire:navigate`, in a panel with `->spa()`, is no morph: `livewire:navigated` covers it, and the first load.
    document.addEventListener('livewire:navigated', () => adjust(document))

    // A table that arrives with a modal, as the library in a Media Field's, is a component of its own, and no morph.
    Livewire.hook('component.init', ({ component }) => adjust(component.el))

    // A keyboard move re-renders the rows and drops focus to the body (WCAG 2.4.3): bring it back to the moved row's control, or its other one where the row reached the end.
    // Filament's reorder buttons, and the up and down actions of a Menu's table (`MenuItemResource`), which a row's `wire:key` finds again.
    let moved = null

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-table-reorder-direction], [data-kami-move]')

        if (! button) {
            return
        }

        if ('kamiMove' in button.dataset) {
            moved = { row: `tr[wire\\:key="${CSS.escape(button.closest('tr')?.getAttribute('wire:key') ?? '')}"]`, controls: '[data-kami-move]', attribute: 'kamiMove', direction: button.dataset.kamiMove }
        } else {
            moved = { row: `[x-sortable-item="${CSS.escape(button.closest('[x-sortable-item]').getAttribute('x-sortable-item'))}"]`, controls: '[data-table-reorder-direction]', attribute: 'tableReorderDirection', direction: button.dataset.tableReorderDirection }
        }
    }, true)

    Livewire.hook('morphed', ({ el }) => {
        adjust(el)

        const row = moved && el.querySelector(moved.row)

        // Another component may answer first: the table's own morph takes it.
        if (! row) {
            return
        }

        const buttons = [...row.querySelectorAll(moved.controls)].filter((button) => ! button.disabled)

        ;(buttons.find((button) => button.dataset[moved.attribute] === moved.direction) ?? buttons[0])?.focus()
        moved = null
    })
})

// A multiple Media Field's grid (`MediaGrid`): the ids in order are the state, moved and removed here, with no request before the form is saved.
document.addEventListener('alpine:init', () => {
    Alpine.data('kamiMediaGrid', ({ state, messages }) => ({
        state,
        items: {},
        picked: {},
        lastPicked: null,
        undoable: null,
        message: '',
        returning: null,

        init() {
            // "Undo" lasts until the list changes again, here or by an answer of the server.
            this.$watch('state', () => String(this.ids) === this.undoable?.after || (this.undoable = null))

            this.$nextTick(() => {
                const sortable = this.$refs.list?.sortable

                // On a touch screen the thumbnails fill the page: a swipe scrolls it, a press held drags.
                sortable?.option('delay', 200)
                sortable?.option('delayOnTouchOnly', true)

                if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    sortable?.option('animation', 0)
                }
            })
        },

        get ids() {
            return Object.values(this.state ?? [])
        },

        // Read by every thumbnail: `ids` would copy the whole list for each, a second per move on hundreds of them.
        get count() {
            return this.state?.length ?? 0
        },

        // What the server knows of the ids it was sent. A name it no longer sends is kept for "Undo", unless the item is still here: it has left the library.
        know(items) {
            const known = { ...this.items, ...items }

            this.ids.forEach((id) => id in items || delete known[id])
            this.items = known
        },

        name(id) {
            return this.items[id]?.name ?? messages.unknown
        },

        // A function, as a name may hold `$&`, which a replacement string would read.
        say(message, id, position = 0) {
            return this.fill(message, { name: this.name(id), position, count: this.count })
        },

        fill(message, values) {
            return messages[message].replace(/:(name|position|count|removed)/g, (placeholder, key) => values[key])
        },

        move(id, to, control = null) {
            const ids = this.ids
            const from = ids.indexOf(id)

            if (from < 0 || to < 0 || to >= ids.length || to === from) {
                return
            }

            ids.splice(to, 0, ...ids.splice(from, 1))
            this.state = ids
            this.message = this.say('moved', id, to + 1)
            this.focus(id, control)
        },

        // A position typed, on Enter or on leaving the input, whose next control keeps the focus it takes.
        place(id, input, next = undefined) {
            const current = this.ids.indexOf(id)
            const typed = /^\s*\d+\s*$/.test(input.value) ? Number(input.value) - 1 : current
            const to = Math.min(Math.max(typed, 0), this.ids.length - 1)

            // First: moving the item blurs the input, which comes back here and must find the place it was given.
            input.value = to + 1

            if (current < 0 || to === current) {
                return
            }

            this.move(id, to, next === undefined ? 'position' : null)
            next && this.refocus(() => next)
        },

        remove(id) {
            const ids = this.ids
            const index = ids.indexOf(id)
            const next = ids[index + 1] ?? ids[index - 1]

            this.state = ids.filter((other) => other !== id)
            this.message = this.say('removed', id)

            if (next) {
                this.focus(next, 'remove')
            } else {
                this.$root.querySelector('.kami-admin-media-grid-actions button')?.focus()
            }
        },

        // `photo-2` before `photo-10`, in the admin's language: the database engines each order names their own way.
        sort() {
            const { compare } = new Intl.Collator(document.documentElement.lang || undefined, { numeric: true })
            const ids = this.ids

            this.replace(ids.toSorted((a, b) => compare(this.name(a), this.name(b))))
            this.message = this.say('sorted')
        },

        // With Shift, every item from the last one ticked to this one.
        pick(id, checked, range) {
            const ids = this.ids
            const from = ids.indexOf(this.lastPicked)
            const to = ids.indexOf(id)

            ;(range && from >= 0 ? ids.slice(Math.min(from, to), Math.max(from, to) + 1) : [id])
                .forEach((one) => checked ? this.picked[one] = true : delete this.picked[one])
            this.lastPicked = id
        },

        // Those still in the Field: an item ticked may have been removed on its own since.
        get selection() {
            return Object.keys(this.picked).length ? this.ids.filter((id) => this.picked[id]) : []
        },

        deselect() {
            this.picked = {}
            this.lastPicked = null
            this.refocus(() => this.sortable())
        },

        removePicked() {
            const removed = this.selection.length

            this.replace(this.ids.filter((id) => ! this.picked[id]))
            this.deselect()
            this.message = this.fill('removed_selected', { removed, count: this.count })
            this.refocus(() => this.$refs.undo)
        },

        // A whole new order or a shorter list, which one "Undo" takes back.
        replace(ids) {
            const before = this.ids

            // A list already in order: an earlier "Undo" still holds.
            if (String(ids) === String(before)) {
                return
            }

            this.undoable = { before, after: String(ids) }
            this.state = ids
        },

        undo() {
            this.state = this.undoable.before
            this.undoable = null
            this.message = this.say('undone')
            this.refocus(() => this.sortable())
        },

        // "Sort by name", or the one item's checkbox where there is nothing to sort.
        sortable() {
            return this.count > 1 ? this.$refs.sort : this.$refs.list.querySelector('[type="checkbox"]')
        },

        // Back to the control used, or to the item's other direction where it reached an end.
        focus(id, control) {
            // Read now: a removed item's button is out of the page by then, where `$refs` finds nothing.
            const list = this.$refs.list

            control && this.refocus(() => {
                const item = list.querySelector(`[x-sortable-item="${CSS.escape(id)}"]`)
                const button = (name) => item?.querySelector(`[data-control="${name}"]:enabled`)

                return button(control) ?? button(control === 'before' ? 'after' : 'before')
            })
        },

        // Alpine moves the element next, which drops its focus to the body (WCAG 2.4.3). One return at a time: a key pressed meanwhile replaces it.
        refocus(control) {
            clearTimeout(this.returning)
            this.returning = setTimeout(() => control()?.focus())
        },

        // Put back where it was once Sortable is done with it: Alpine moves the elements itself, from the order it last drew.
        drop({ item, to, oldDraggableIndex, newDraggableIndex }) {
            queueMicrotask(() => {
                const others = [...to.querySelectorAll(':scope > [x-sortable-item]')].filter((other) => other !== item)

                to.insertBefore(item, others[oldDraggableIndex] ?? null)
                this.move(item.getAttribute('x-sortable-item'), newDraggableIndex)
            })
        },
    }))

    // An image's Focal point (`admin/focal-point.blade.php`): `x` and `y` from 0 to 1, at the three decimals `SaveMedia` stores. No request before the form is saved.
    Alpine.data('kamiFocalPoint', ({ state, messages }) => ({
        state,
        message: '',

        // A tenth of a percent is a thousandth of the image.
        percent(axis) {
            return Math.round(this.state[axis] * 1000) / 10
        },

        get position() {
            if (this.percent('x') === 50 && this.percent('y') === 50) {
                return messages.centre
            }

            return messages.position.replace(/:(x|y)/g, (placeholder, axis) => this.percent(axis).toLocaleString(document.documentElement.lang || undefined))
        },

        move(x, y) {
            const within = (value) => Math.round(Math.min(Math.max(value, 0), 1) * 1000) / 1000

            this.state = { x: within(x), y: within(y) }
            // So that a later return to the centre is said again.
            this.message = ''
        },

        // The marker takes the focus, which says the new position and lets the arrow keys adjust it.
        point({ currentTarget, clientX, clientY, detail }) {
            const { left, top, width, height } = currentTarget.getBoundingClientRect()

            // A click sent with no pointer, by assistive technology, has no position: 0, 0 would be the corner.
            detail && this.move((clientX - left) / width, (clientY - top) / height)
            this.$nextTick(() => this.$refs.marker.focus({ preventScroll: true }))
        },

        nudge(event) {
            const [x, y] = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key] ?? []

            // With Alt, Control or Command, a shortcut of the browser's or of a screen reader's.
            if (x === undefined || event.altKey || event.ctrlKey || event.metaKey) {
                return
            }

            const step = event.shiftKey ? 0.1 : 0.01

            event.preventDefault()
            this.move(this.state.x + x * step, this.state.y + y * step)
        },

        type(axis, input) {
            const typed = input.value

            // An emptied input, or one the browser cannot read, returns to the value it had.
            if (typed !== '') {
                const { x, y } = { ...this.state, [axis]: Number(typed) / 100 }

                this.move(x, y)
            }

            // Also when the value stays the same, where Alpine redraws nothing.
            input.value = this.percent(axis)

            // Said when it is not what was typed, as past an edge.
            if (typed === '' || Number(typed) !== this.percent(axis)) {
                this.message = this.position
            }
        },

        centre() {
            this.move(0.5, 0.5)
            this.message = this.position
        },
    }))

    // The folders above the library in that grid's modal: opened in the table's own state, as a link would leave the form.
    Alpine.data('kamiMediaFolders', () => ({
        opening: false,

        open(folder) {
            this.opening = true
            this.$wire.set('tableFilters.folder.value', folder)
        },

        // The button pressed has gone with the folder left: the open one's name takes the focus as it arrives, which also says it (WCAG 2.4.3).
        opened(name) {
            this.opening && this.$nextTick(() => name.focus())
            this.opening = false
        },
    }))

    // "Add all" there: ticks what the folder, the search and the filters show, beside what is ticked already, then sends the modal's form. Inside Filament's table component, whose selection it reads and fills.
    Alpine.data('kamiAddAll', ({ max, messages }) => ({
        message: '',
        busy: false,

        refuse(message, count = 0) {
            const number = (value) => value.toLocaleString(document.documentElement.lang || undefined)

            this.message = messages[message].replace(':count', number(count)).replace(':max', number(max))
        },

        async addAll() {
            // Those the Field does not hold, counted by the server: past the limit, no id is asked for.
            const listed = Number(this.$refs.allSelectableRecordsCount.value)

            this.message = ''
            await this.$nextTick()

            if (listed > max) {
                return this.refuse('too_many', listed)
            }

            if (! listed && ! this.selectedRecords.size) {
                return this.refuse('none')
            }

            this.busy = true

            try {
                const ids = await this.$wire.getAllSelectableTableRecordKeys()
                const count = new Set([...this.selectedRecords, ...ids]).size

                if (count > max) {
                    return this.refuse('too_many', count)
                }

                this.selectRecords(ids)
                await this.$nextTick()
                this.$root.closest('form').requestSubmit()
            } finally {
                this.busy = false
            }
        },
    }))
})

// An upload that takes images only (`MediaResource::fileInput()`) says so in a sentence: Filament lets no field word this refusal, and FilePond's own, "Expects {allButLastType} or {lastType}", misreads a single type.
// ponytail: tied to FilePond's `init` event, with `tests/Browser/MediaLibraryTest.php` as its alarm; it goes once Filament lets a field set that label (#580).
document.addEventListener('FilePond:init', ({ target, detail }) => {
    const sentence = target.closest('[data-kami-refused]')?.dataset.kamiRefused

    if (sentence) {
        detail.pond.setOptions({ fileValidateTypeLabelExpectedTypes: sentence })
    }
})
