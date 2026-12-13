// The Shame Zone is capped at 3 (see WandererState.shame), so it's drawn
// as three pips beside the Health bar rather than a small text line —
// same size and weight as the Health readout so it's hard to miss.
const MAX_SHAME = 3;

export function ShameTrack({
    shame,
    className = '',
}: {
    shame: number;
    className?: string;
}) {
    if (shame <= 0) {
        return null;
    }

    return (
        <div
            className={`flex items-center gap-1.5 rounded-md border border-rose-300 bg-rose-50 px-1.5 py-0.5 text-xs font-semibold text-rose-700 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300 ${className}`}
            title={`Shame ${shame}/${MAX_SHAME}`}
        >
            <span aria-hidden>😳</span>
            <span>Shame</span>
            <span className="ml-auto flex items-center gap-1">
                {Array.from({ length: MAX_SHAME }, (_, i) => (
                    <span
                        key={i}
                        className={`h-2.5 w-2.5 rounded-full border border-rose-500 ${
                            i < shame ? 'bg-rose-500' : 'bg-transparent'
                        }`}
                    />
                ))}
            </span>
            <span className="tabular-nums">
                {Math.min(shame, MAX_SHAME)}/{MAX_SHAME}
            </span>
        </div>
    );
}
