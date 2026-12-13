import { useEffect, useRef, useState } from 'preact/hooks';

/*
 * A list put in order (Saved Replies, Workflows), a level at a time: a row (.order-row) is dragged
 * by its handle onto another of its level, before or after it by which half it's over; or moved up
 * and down with its menu, which keeps the focus. level(item): the items of its level, in order;
 * sort(ids): saves a level's new order; row(id): the selector of an item's row.
 */
export function useOrder({ level, sort, row }) {
    const [drag, setDrag] = useState(null);
    const [drop, setDrop] = useState(null);
    // A row's menu to focus once the list is drawn again (moved with the keyboard).
    const focusAfter = useRef(null);
    useEffect(() => {
        if (focusAfter.current) {
            const trigger = document.querySelector(row(focusAfter.current) + ' summary');
            focusAfter.current = null;
            trigger && trigger.focus();
        }
    });

    const move = (item, by) => {
        const ids = level(item).map(one => one.id);
        const at = ids.indexOf(item.id);
        if (at + by < 0 || at + by >= ids.length) {
            return;
        }
        ids.splice(at, 1);
        ids.splice(at + by, 0, item.id);
        focusAfter.current = item.id;
        sort(ids);
    };

    // A row is draggable while its handle is held (set on the element: no redraw).
    const handle = {
        onPointerDown: event => { event.currentTarget.closest('.order-row').draggable = true; },
        onPointerUp: event => { event.currentTarget.closest('.order-row').draggable = false; },
    };
    const rowClass = item => (drag && drag.id === item.id ? ' order-row--dragged' : '')
        + (drop && drop.id === item.id ? (drop.after ? ' order-row--drop-after' : ' order-row--drop-before') : '');
    const rowProps = item => ({
        onDragStart: event => {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', item.name);
            setDrag(item);
        },
        onDragEnd: event => {
            event.currentTarget.draggable = false;
            setDrag(null);
            setDrop(null);
        },
        onDragOver: event => {
            if (!drag || drag.id === item.id || !level(drag).some(one => one.id === item.id)) {
                return;
            }
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            const box = event.currentTarget.getBoundingClientRect();
            const after = event.clientY > box.top + box.height / 2;
            if (!drop || drop.id !== item.id || drop.after !== after) {
                setDrop({ id: item.id, after });
            }
        },
        onDrop: event => {
            event.preventDefault();
            if (drag && drop) {
                const ids = level(drag).map(one => one.id).filter(id => id !== drag.id);
                ids.splice(ids.indexOf(drop.id) + (drop.after ? 1 : 0), 0, drag.id);
                sort(ids);
            }
            setDrag(null);
            setDrop(null);
        },
    });

    return { move, handle, rowClass, rowProps };
}
