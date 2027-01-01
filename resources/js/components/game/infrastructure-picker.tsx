import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import {
    INFRASTRUCTURE_DESCRIPTIONS,
    INFRASTRUCTURE_LABELS,
} from '@/lib/infrastructure';
import type { InfrastructureType } from '@/types/game';

interface InfrastructurePickerProps {
    pool: Record<InfrastructureType, number>;
    placed: number;
    cap: number;
    selected: InfrastructureType | null;
    onSelect: (type: InfrastructureType | null) => void;
    lastPlaced: InfrastructureType | null;
    onUndo: () => void;
    processing: boolean;
}

/** Choose a token type here, then click a space on the map to place it. */
export function InfrastructurePicker({
    pool,
    placed,
    cap,
    selected,
    onSelect,
    lastPlaced,
    onUndo,
    processing,
}: InfrastructurePickerProps) {
    return (
        <>
            <p className="mb-1 text-sm font-medium">
                Infrastructure ({placed}/{cap} placed this turn)
            </p>
            <div className="flex flex-col gap-1">
                {(
                    Object.keys(INFRASTRUCTURE_LABELS) as InfrastructureType[]
                ).map((type) => (
                    <Tooltip key={type}>
                        <TooltipTrigger asChild>
                            <button
                                type="button"
                                disabled={pool[type] <= 0 || placed >= cap}
                                onClick={() =>
                                    onSelect(selected === type ? null : type)
                                }
                                className={`flex items-center justify-between rounded-md border p-2 text-left text-xs disabled:opacity-40 ${
                                    selected === type
                                        ? 'border-primary bg-primary/10'
                                        : ''
                                }`}
                            >
                                <span>{INFRASTRUCTURE_LABELS[type]}</span>
                                <span className="text-muted-foreground">
                                    {pool[type]} left
                                </span>
                            </button>
                        </TooltipTrigger>
                        <TooltipContent>
                            {INFRASTRUCTURE_DESCRIPTIONS[type]}
                        </TooltipContent>
                    </Tooltip>
                ))}
            </div>

            {lastPlaced && (
                <Button
                    variant="ghost"
                    size="sm"
                    className="mt-2 w-full"
                    disabled={processing}
                    onClick={onUndo}
                >
                    ↩️ Undo last placement ({INFRASTRUCTURE_LABELS[lastPlaced]})
                </Button>
            )}
        </>
    );
}
