import { Form, Head, Link, router, setLayoutProps } from '@inertiajs/react';
import {
    createRestock,
    generate,
    index,
    show,
} from '@/actions/App/Http/Controllers/PurchaseController';
import Heading from '@/components/heading';
import ExportMenu from '@/components/export-menu';
import InputError from '@/components/input-error';
import SelectField from '@/components/select-field';
import ConfirmAction from '@/components/confirm-action';
import WeekSelect from '@/components/week-select';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useFormat } from '@/hooks/use-format';
import { useTranslation } from '@/hooks/use-translation';
import { StatusBadge } from '@/components/status-badge';
import { useCanDo } from '@/hooks/use-can-do';
import SortHeader, { sortQuery } from '@/components/sort-header';
import type { SortState } from '@/components/sort-header';

type Purchase = {
    id: number;
    reference: string | null;
    shop: { id: number; name: string };
    week: string;
    status: string;
    kind: string;
    zone: string | null;
    expected_total: number;
    actual_total: number;
    amount_due: number;
    net_paid: number;
};

type Paginated = { data: Purchase[]; total: number };

type Props = {
    sort: SortState;
    purchaseOrders: Paginated;
    week: string;
    weeks: string[];
    filters: {
        shop: number | null;
        status: string | null;
        zone: number | null;
    };
    zones: { id: number; name: string }[];
    statuses: string[];
    shops: { id: number; name: string }[];
    pending_lines: number;
    unassigned_lines: number;
    /** Purchase orders of the week (all filters of the list aside): tells "all bought" from "nothing to buy". */
    week_purchase_orders: number;
    summary: {
        advances: number;
        shops: {
            shop_id: number;
            name: string;
            purchase: number;
            allocated_advance: number;
            to_finance: number;
        }[];
    };
    accounts: {
        shop_id: number;
        name: string;
        ordered: number;
        received: number;
        paid: number;
        debt: number;
    }[];
};

export default function PurchasesIndex({
    purchaseOrders,
    week,
    weeks,
    filters,
    zones,
    statuses,
    shops,
    pending_lines: pendingLines,
    week_purchase_orders: weekPurchaseOrders,
    unassigned_lines: unassignedLines,
    summary,
    accounts,
    sort,
}: Props) {
    const canGenerate = useCanDo('purchases.generate');
    const { t } = useTranslation();
    const { money, date } = useFormat();

    setLayoutProps({
        breadcrumbs: [{ title: t('purchases.title'), href: index() }],
    });

    const apply = (patch: Record<string, string>): void => {
        const next: Record<string, string> = {
            week,
            shop: filters.shop === null ? '' : String(filters.shop),
            status: filters.status ?? '',
            zone: filters.zone === null ? '' : String(filters.zone),
            ...sortQuery(sort),
            ...patch,
        };

        router.get(
            index.url(),
            Object.fromEntries(Object.entries(next).filter(([, v]) => v)),
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title={t('purchases.head')} />

            <div className="space-y-8 p-4">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <Heading
                        title={t('purchases.title')}
                        description={t('purchases.description')}
                    />
                    <div className="flex flex-wrap items-center gap-2">
                        {canGenerate && (
                            <Button asChild variant="infoOutline">
                                <Link href={createRestock()}>
                                    {t('purchases.restock.open')}
                                </Link>
                            </Button>
                        )}
                        <ExportMenu
                            view="purchases"
                            query={{ week, ...filters, ...sortQuery(sort) }}
                        />
                    </div>
                </div>

                <div className="flex flex-wrap items-end gap-4">
                    <div className="grid w-fit min-w-64 gap-1">
                        <Label htmlFor="purchases-week">
                            {t('purchases.generate.week')}
                        </Label>
                        <WeekSelect
                            id="purchases-week"
                            weeks={weeks}
                            value={week}
                            onChange={(value) => apply({ week: value })}
                        />
                    </div>
                    <div className="grid w-fit min-w-64 gap-1">
                        <Label htmlFor="purchases-zone">
                            {t('purchases.generate.zone')}
                        </Label>
                        <SelectField
                            id="purchases-zone"
                            searchable
                            name="zone"
                            defaultValue={String(filters.zone ?? '')}
                            onChange={(value) => apply({ zone: value })}
                            options={[
                                {
                                    value: '',
                                    label: t('purchases.generate.all_zones'),
                                },
                                ...zones.map((zone) => ({
                                    value: String(zone.id),
                                    label: zone.name,
                                })),
                            ]}
                        />
                    </div>
                </div>

                <section className="space-y-3 rounded-lg border border-border p-4">
                    <h2 className="text-base font-semibold">
                        {t('purchases.generate.title')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t('purchases.generate.description')}
                    </p>
                    <p className="text-sm">
                        {pendingLines > 0
                            ? t('purchases.generate.pending', {
                                  count: pendingLines,
                              })
                            : weekPurchaseOrders > 0
                              ? t('purchases.generate.nothing_pending')
                              : t('purchases.generate.nothing_to_buy')}
                        {unassignedLines > 0 && (
                            <span className="block text-destructive">
                                {t('purchases.generate.unassigned', {
                                    count: unassignedLines,
                                })}
                            </span>
                        )}
                    </p>
                    {canGenerate && (
                        <Form
                            {...generate.form()}
                            className="flex flex-wrap items-end gap-3"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="week"
                                        value={week}
                                    />
                                    <input
                                        type="hidden"
                                        name="zone_id"
                                        value={filters.zone ?? ''}
                                    />
                                    <InputError message={errors.week} />
                                    <ConfirmAction
                                        variant="info"
                                        label={t('purchases.generate.submit')}
                                        title={t(
                                            'purchases.generate.confirm_title',
                                        )}
                                        description={t(
                                            'purchases.generate.confirm_body',
                                        )}
                                        disabled={
                                            processing ||
                                            (pendingLines === 0 &&
                                                unassignedLines === 0)
                                        }
                                    />
                                </>
                            )}
                        </Form>
                    )}
                </section>

                <section className="space-y-4">
                    <h2 className="text-base font-semibold">
                        {t('purchases.orders_title')}
                    </h2>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid gap-2">
                            <Label htmlFor="filter-shop">
                                {t('purchases.filters.shop')}
                            </Label>
                            <SelectField
                                id="filter-shop"
                                searchable
                                name="shop"
                                defaultValue={String(filters.shop ?? '')}
                                onChange={(value) => apply({ shop: value })}
                                options={[
                                    {
                                        value: '',
                                        label: t('purchases.filters.all_shops'),
                                    },
                                    ...shops.map((shop) => ({
                                        value: String(shop.id),
                                        label: shop.name,
                                    })),
                                ]}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="filter-status">
                                {t('purchases.filters.status')}
                            </Label>
                            <SelectField
                                id="filter-status"
                                name="status"
                                defaultValue={filters.status ?? ''}
                                onChange={(value) => apply({ status: value })}
                                options={[
                                    {
                                        value: '',
                                        label: t(
                                            'purchases.filters.all_statuses',
                                        ),
                                    },
                                    ...statuses.map((status) => ({
                                        value: status,
                                        label: t(
                                            `purchases.statuses.${status}`,
                                        ),
                                    })),
                                ]}
                            />
                        </div>
                    </div>

                    {purchaseOrders.data.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('purchases.empty')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr>
                                        <SortHeader
                                            column="reference"
                                            state={sort}
                                        >
                                            {t('purchases.columns.reference')}
                                        </SortHeader>
                                        <SortHeader column="shop" state={sort}>
                                            {t('purchases.columns.shop')}
                                        </SortHeader>
                                        <SortHeader
                                            column="status"
                                            state={sort}
                                        >
                                            {t('purchases.columns.status')}
                                        </SortHeader>
                                        <SortHeader
                                            column="expected"
                                            state={sort}
                                            align="right"
                                        >
                                            {t('purchases.columns.expected')}
                                        </SortHeader>
                                        <SortHeader
                                            column="actual"
                                            state={sort}
                                            align="right"
                                        >
                                            {t('purchases.columns.actual')}
                                        </SortHeader>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.columns.paid')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.columns.remaining')}
                                        </th>
                                        <th className="px-4 py-2 font-medium">
                                            {t('purchases.columns.next')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {purchaseOrders.data.map((purchase) => (
                                        <tr
                                            key={purchase.id}
                                            className="border-t border-border"
                                        >
                                            <td className="px-4 py-2">
                                                <Link
                                                    href={show(purchase.id)}
                                                    className="underline underline-offset-4"
                                                >
                                                    {purchase.reference}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-2 font-medium">
                                                {purchase.shop.name}
                                                {purchase.zone && (
                                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                        · {purchase.zone}
                                                    </span>
                                                )}
                                                {purchase.kind ===
                                                    'restock' && (
                                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                        {t(
                                                            'purchases.restock.badge',
                                                        )}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-4 py-2">
                                                <StatusBadge
                                                    group="purchases"
                                                    status={purchase.status}
                                                />
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(purchase.expected_total)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(purchase.actual_total)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(purchase.net_paid)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {purchase.status === 'draft' ||
                                                purchase.status === 'cancelled'
                                                    ? ''
                                                    : money(
                                                          Math.max(
                                                              0,
                                                              purchase.amount_due -
                                                                  purchase.net_paid,
                                                          ),
                                                      )}
                                            </td>
                                            <td className="px-4 py-2">
                                                {t(
                                                    `purchases.next_step.${purchase.status}`,
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="space-y-3">
                    <Heading
                        variant="small"
                        title={`${t('purchases.summary.title')} — ${date(week)}`}
                        description={t('purchases.summary.description')}
                    />
                    <p className="text-sm">
                        {t('purchases.summary.advances')} :{' '}
                        <strong>{money(summary.advances)}</strong>
                    </p>
                    {summary.shops.length > 0 && (
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-2 font-medium">
                                            {t('purchases.columns.shop')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.summary.purchase')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.summary.allocated')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.summary.to_finance')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {summary.shops.map((row) => (
                                        <tr
                                            key={row.shop_id}
                                            className="border-t border-border"
                                        >
                                            <td className="px-4 py-2 font-medium">
                                                {row.name}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(row.purchase)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(row.allocated_advance)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {row.to_finance > 0 ? (
                                                    money(row.to_finance)
                                                ) : (
                                                    <span className="text-success-text">
                                                        {row.to_finance < 0
                                                            ? t(
                                                                  'purchases.summary.surplus',
                                                                  {
                                                                      amount: money(
                                                                          -row.to_finance,
                                                                      ),
                                                                  },
                                                              )
                                                            : t(
                                                                  'purchases.summary.covered',
                                                              )}
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="text-xs text-muted-foreground">
                        {t('purchases.summary.to_finance_help')}
                    </p>
                </section>

                {accounts.length > 0 && (
                    <section className="space-y-3">
                        <Heading
                            variant="small"
                            title={t('purchases.accounts.title')}
                            description={t('purchases.accounts.description')}
                        />
                        <div className="overflow-x-auto rounded-lg border border-border">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/50 text-muted-foreground">
                                    <tr>
                                        <th className="px-4 py-2 font-medium">
                                            {t('purchases.columns.shop')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.accounts.ordered')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.accounts.received')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.accounts.paid')}
                                        </th>
                                        <th className="px-4 py-2 text-right font-medium">
                                            {t('purchases.accounts.debt')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {accounts.map((account) => (
                                        <tr
                                            key={account.shop_id}
                                            className="border-t border-border"
                                        >
                                            <td className="px-4 py-2 font-medium">
                                                {account.name}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(account.ordered)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(account.received)}
                                            </td>
                                            <td className="px-4 py-2 text-right">
                                                {money(account.paid)}
                                            </td>
                                            <td className="px-4 py-2 text-right font-medium">
                                                {money(account.debt)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}
