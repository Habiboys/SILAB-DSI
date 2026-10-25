const VIEWS = [
    { key: "matrix", label: "Matriks izin" },
    { key: "assign", label: "Atur izin" },
];

export default function PermissionViewTabs({ value, onChange, id }) {
    const handleKeyDown = (event) => {
        const index = VIEWS.findIndex((view) => view.key === value);
        const next = event.key === "Home" ? 0 : event.key === "End" ? VIEWS.length - 1
            : event.key === "ArrowRight" ? (index + 1) % VIEWS.length
            : event.key === "ArrowLeft" ? (index - 1 + VIEWS.length) % VIEWS.length : null;
        if (next === null) return;
        event.preventDefault();
        onChange(VIEWS[next].key);
        event.currentTarget.parentElement.querySelectorAll('[role="tab"]')[next].focus();
    };

    return (
        <div className="tabs tabs-box mb-4 w-fit" role="tablist" aria-label="Mode pengaturan izin">
            {VIEWS.map((view) => (
                <button key={view.key} id={`${id}-${view.key}`} type="button" role="tab"
                    aria-selected={value === view.key} aria-controls={`${id}-panel`}
                    tabIndex={value === view.key ? 0 : -1} onKeyDown={handleKeyDown}
                    onClick={() => onChange(view.key)} className={`tab min-h-11 ${value === view.key ? "tab-active" : ""}`}>
                    {view.label}
                </button>
            ))}
        </div>
    );
}
