/**
 * A view of one prop that always shows its CURRENT value.
 *
 * `const e = props.expense` keeps the object of the first render: after an action (approve, launch, change status) Inertia
 * delivers new props to the same component, but `e` would still point at the old object and the page would not change
 * until a reload. `live(props, 'expense')` reads through the props every time, in the script and in the template.
 */
export function live(props, key) {
    const current = () => props[key] ?? {};

    return new Proxy({}, {
        get: (_, name) => current()[name],
        has: (_, name) => name in current(),
        ownKeys: () => Reflect.ownKeys(current()),
        getOwnPropertyDescriptor: (_, name) => ({ enumerable: true, configurable: true, value: current()[name] }),
    });
}
