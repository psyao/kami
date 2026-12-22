// Filament's tables, adjusted where their markup falls short of WCAG 2.2 AA.
// ponytail: tied to Filament's table markup, with `tests/Browser/EntryListTest.php` and `tests/Browser/MenusTest.php` as its alarms: they fail once Filament changes the move buttons, the selection checkbox, a row's `wire:key` or the reorder focus. Each part goes once Filament covers it (#580).
document.addEventListener('livewire:init', () => {
    // Filament keeps the move buttons out of the Tab order (filamentphp/filament#20713): a keyboard user without a screen reader could not move a row (WCAG 2.1.1). `kami.css` shows them.
    const reachMoveButtons = (root) => root.querySelectorAll('[data-table-reorder-direction][tabindex]').forEach((button) => button.removeAttribute('tabindex'))

    // Filament names a selection checkbox after the record's key, a ULID for an Entry or a Media item (WCAG 2.4.6): its own translated label, with the row's title or name in the key's place.
    const nameCheckboxes = (root) => root.querySelectorAll('.fi-ta-record-checkbox').forEach((checkbox) => {
        const cell = (column) => checkbox.closest('tr')?.querySelector(`[wire\\:key$=".column.${column}"] .fi-ta-text`)?.textContent.trim()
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
        message: '',
        returning: null,

        init() {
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

        know(items) {
            this.items = { ...this.items, ...items }
        },

        name(id) {
            return this.items[id]?.name ?? messages.unknown
        },

        // A function, as a name may hold `$&`, which a replacement string would read.
        say(message, id, position = 0) {
            const values = { name: this.name(id), position, count: this.ids.length }

            return messages[message].replace(/:(name|position|count)/g, (placeholder, key) => values[key])
        },

        count() {
            return this.say('count')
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
            const name = this.name(id)

            this.state = ids.filter((other) => other !== id)
            this.message = messages.removed.replace(/:(name|count)/g, (placeholder, key) => ({ name, count: this.ids.length })[key])

            if (next) {
                this.focus(next, 'remove')
            } else {
                this.$root.querySelector('.kami-admin-media-grid-actions button')?.focus()
            }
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
})
