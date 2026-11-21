import { Form } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { Dispatch, SetStateAction } from 'react';
import { update } from '@/actions/App/Http/Controllers/ProductComponentController';
import { Hint } from '@/components/hint';
import InputError from '@/components/input-error';
import { SaveBar } from '@/components/save-bar';
import SelectField from '@/components/select-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormat } from '@/hooks/use-format';
import { useTranslation } from '@/hooks/use-translation';

export type ComponentLine = {
    component_product_id: number;
    name: string;
    unit: string;
    quantity: number;
};

export type ComponentOption = {
    id: number;
    name: string;
    unit: string;
    purchase_price: number | null;
};

export type ComponentRow = {
    key: number;
    product_id: string;
    quantity: string;
};

type Props = {
    productId: number;
    components: ComponentLine[];
    options: ComponentOption[];
    /** The products this one is a component of: when there are some, it cannot be made of others. */
    usedIn: string[];
    laborCost: number;
    otherCost: number;
};

let nextKey = 0;

export function newComponentRow(productId = '', quantity = '1'): ComponentRow {
    return { key: nextKey++, product_id: productId, quantity };
}

type RowsProps = {
    labor: string;
    setLabor: Dispatch<SetStateAction<string>>;
    other: string;
    setOther: Dispatch<SetStateAction<string>>;
    rows: ComponentRow[];
    setRows: Dispatch<SetStateAction<ComponentRow[]>>;
    options: ComponentOption[];
    errors: Record<string, string | undefined>;
};

/** A quantity typed as 0,5, 0.5 or as a fraction (1/15). NaN when it is not a number. */
export function parseQuantity(text: string): number {
    const [top, bottom] = text.replace(/\s/g, '').replace(/,/g, '.').split('/');

    if (bottom === undefined) {
        return top === '' ? NaN : Number(top);
    }

    return Number(bottom) > 0 ? Number(top) / Number(bottom) : NaN;
}

/** The editable lines of a composition: one component and its quantity per manufactured unit. */
export function ComponentRows({
    rows,
    setRows,
    options,
    errors,
    labor,
    setLabor,
    other,
    setOther,
}: RowsProps) {
    const { t } = useTranslation();
    const { money } = useFormat();

    const priceOf = (productId: string): number | null =>
        options.find((option) => String(option.id) === productId)
            ?.purchase_price ?? null;
    const lineCost = (row: ComponentRow): number | null => {
        const price = priceOf(row.product_id);
        const quantity = parseQuantity(row.quantity);

        return price === null || !Number.isFinite(quantity)
            ? null
            : Math.round(price * quantity * 100) / 100;
    };
    const costs = rows.map(lineCost);
    const amountOf = (text: string): number => {
        const amount = Number(text.replace(/\s/g, '').replace(',', '.'));

        return Number.isFinite(amount) ? amount : 0;
    };
    const total =
        costs.reduce<number>((sum, cost) => sum + (cost ?? 0), 0) +
        amountOf(labor) +
        amountOf(other);
    const missing = rows.some(
        (row, index) => row.product_id !== '' && costs[index] === null,
    );

    const patch = (key: number, change: Partial<ComponentRow>): void =>
        setRows((current) =>
            current.map((row) =>
                row.key === key ? { ...row, ...change } : row,
            ),
        );

    return (
        <div className="space-y-4">
            {rows.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {t('catalog.components.empty')}
                </p>
            )}

            {rows.map((row, index) => (
                <div
                    key={row.key}
                    className="grid items-start gap-2 sm:grid-cols-[1fr_9rem_auto]"
                >
                    <div className="grid gap-1">
                        <Label
                            htmlFor={`component-${row.key}`}
                            className="sm:sr-only"
                        >
                            {t('catalog.components.product')}
                        </Label>
                        <SelectField
                            id={`component-${row.key}`}
                            searchable
                            name={`components[${index}][component_product_id]`}
                            required
                            defaultValue={row.product_id}
                            onChange={(value) =>
                                patch(row.key, { product_id: value })
                            }
                            options={[
                                {
                                    value: '',
                                    label: t('catalog.components.choose'),
                                },
                                ...options.map((option) => ({
                                    value: String(option.id),
                                    label:
                                        option.purchase_price === null
                                            ? `${option.name} (${option.unit})`
                                            : `${option.name} (${option.unit}) · ${money(option.purchase_price)}`,
                                })),
                            ]}
                        />
                        <InputError
                            message={
                                errors[
                                    `components.${index}.component_product_id`
                                ]
                            }
                        />
                    </div>

                    <div className="grid gap-1">
                        <Label
                            htmlFor={`component-qty-${row.key}`}
                            className="sm:sr-only"
                        >
                            {t('catalog.components.quantity')}
                        </Label>
                        <Input
                            id={`component-qty-${row.key}`}
                            name={`components[${index}][quantity]`}
                            type="text"
                            inputMode="decimal"
                            required
                            value={row.quantity}
                            onChange={(event) =>
                                patch(row.key, {
                                    quantity: event.target.value,
                                })
                            }
                            placeholder={t(
                                'catalog.components.quantity_placeholder',
                            )}
                        />
                        <InputError
                            message={errors[`components.${index}.quantity`]}
                        />
                        {costs[index] !== null && (
                            <p className="text-xs text-muted-foreground">
                                {t('catalog.components.line_cost', {
                                    amount: money(costs[index]),
                                })}
                            </p>
                        )}
                    </div>

                    <Hint label={t('catalog.components.remove')}>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            onClick={() =>
                                setRows((current) =>
                                    current.filter(
                                        (item) => item.key !== row.key,
                                    ),
                                )
                            }
                        >
                            <Trash2 className="h-4 w-4" />
                            <span className="sr-only">
                                {t('catalog.components.remove')}
                            </span>
                        </Button>
                    </Hint>
                </div>
            ))}

            <InputError message={errors.components} />

            {rows.length > 0 && (
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="labor_cost">
                            {t('catalog.components.labor')}
                        </Label>
                        <Input
                            id="labor_cost"
                            name="labor_cost"
                            type="text"
                            inputMode="decimal"
                            value={labor}
                            onChange={(event) => setLabor(event.target.value)}
                            placeholder="0"
                        />
                        <p className="text-xs text-muted-foreground">
                            {t('catalog.components.labor_help')}
                        </p>
                        <InputError message={errors.labor_cost} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="other_cost">
                            {t('catalog.components.other')}
                        </Label>
                        <Input
                            id="other_cost"
                            name="other_cost"
                            type="text"
                            inputMode="decimal"
                            value={other}
                            onChange={(event) => setOther(event.target.value)}
                            placeholder="0"
                        />
                        <p className="text-xs text-muted-foreground">
                            {t('catalog.components.other_help')}
                        </p>
                        <InputError message={errors.other_cost} />
                    </div>
                </div>
            )}

            {rows.length > 0 && (
                <p className="text-sm font-medium">
                    {t('catalog.components.total_cost', {
                        amount: money(total),
                    })}
                    {missing && (
                        <span className="ml-2 font-normal text-muted-foreground">
                            {t('catalog.components.price_missing')}
                        </span>
                    )}
                </p>
            )}

            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() =>
                    setRows((current) => [...current, newComponentRow()])
                }
            >
                <Plus className="h-4 w-4" />
                {t('catalog.components.add')}
            </Button>
        </div>
    );
}

export default function ProductComponents({
    productId,
    components,
    options,
    usedIn,
    laborCost,
    otherCost,
}: Props) {
    const { t } = useTranslation();
    const [rows, setRows] = useState<ComponentRow[]>(() =>
        components.map((component) =>
            newComponentRow(
                String(component.component_product_id),
                String(component.quantity),
            ),
        ),
    );

    const [labor, setLabor] = useState<string>(
        laborCost > 0 ? String(laborCost) : '',
    );

    const [other, setOther] = useState<string>(
        otherCost > 0 ? String(otherCost) : '',
    );

    if (usedIn.length > 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('catalog.components.is_component', {
                    products: usedIn.join(', '),
                })}
            </p>
        );
    }

    return (
        <Form
            {...update.form(productId)}
            options={{ preserveScroll: true }}
            setDefaultsOnSuccess
            className="space-y-4"
        >
            {({ processing, isDirty, errors: formErrors }) => {
                const errors: Record<string, string | undefined> = formErrors;

                return (
                    <>
                        <ComponentRows
                            rows={rows}
                            setRows={setRows}
                            options={options}
                            errors={errors}
                            labor={labor}
                            setLabor={setLabor}
                            other={other}
                            setOther={setOther}
                        />

                        <SaveBar
                            dirty={isDirty || rows.length !== components.length}
                            processing={processing}
                        >
                            {t('catalog.components.save')}
                        </SaveBar>
                    </>
                );
            }}
        </Form>
    );
}
