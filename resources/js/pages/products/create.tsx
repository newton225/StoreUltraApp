import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { useState } from 'react';
import {
    create,
    index,
    store,
} from '@/actions/App/Http/Controllers/ProductController';
import { FieldLabel } from '@/components/field-label';
import Heading from '@/components/heading';
import PriceFields from '@/components/price-fields';
import {
    ComponentRows,
    newComponentRow,
} from '@/components/product-components';
import type {
    ComponentOption,
    ComponentRow,
} from '@/components/product-components';
import type { ShopOption } from '@/components/product-fields';
import ProductFields from '@/components/product-fields';
import { SaveBar } from '@/components/save-bar';
import { Checkbox } from '@/components/ui/checkbox';
import { useTranslation } from '@/hooks/use-translation';
import { formGrid } from '@/lib/form-layout';

type Props = {
    shops: ShopOption[];
    today: string;
    componentOptions: ComponentOption[];
};

export default function CreateProduct({
    shops,
    today,
    componentOptions,
}: Props) {
    const { t } = useTranslation();
    const [composed, setComposed] = useState(false);
    const [rows, setRows] = useState<ComponentRow[]>([]);
    const [labor, setLabor] = useState('');
    const [other, setOther] = useState('');

    setLayoutProps({
        breadcrumbs: [
            { title: t('catalog.products.title'), href: index() },
            { title: t('catalog.products.create_title'), href: create() },
        ],
    });

    return (
        <>
            <Head title={t('catalog.products.create_title')} />

            <div className="max-w-4xl space-y-6 p-4">
                <Heading
                    title={t('catalog.products.create_title')}
                    description={t('catalog.products.create_description')}
                />

                <Form
                    setDefaultsOnSuccess
                    {...store.form()}
                    className={formGrid}
                >
                    {({ processing, isDirty, errors: formErrors }) => {
                        const errors: Record<string, string | undefined> =
                            formErrors;

                        return (
                            <>
                                <div className="grid gap-2 md:col-span-6">
                                    <div className="flex items-center space-x-3">
                                        <Checkbox
                                            id="composed"
                                            checked={composed}
                                            onCheckedChange={(checked) => {
                                                const on = checked === true;
                                                setComposed(on);

                                                if (on && rows.length === 0) {
                                                    setRows([
                                                        newComponentRow(),
                                                    ]);
                                                }
                                            }}
                                        />
                                        <FieldLabel
                                            htmlFor="composed"
                                            help={t(
                                                'catalog.products.form.composed_help',
                                            )}
                                        >
                                            {t(
                                                'catalog.products.form.composed',
                                            )}
                                        </FieldLabel>
                                    </div>
                                </div>
                                <ProductFields
                                    shops={shops}
                                    errors={errors}
                                    composed={composed}
                                />
                                {composed && (
                                    <div className="space-y-3 md:col-span-6">
                                        <Heading
                                            variant="small"
                                            title={t(
                                                'catalog.components.title',
                                            )}
                                            description={t(
                                                'catalog.components.create_description',
                                            )}
                                        />
                                        <ComponentRows
                                            rows={rows}
                                            setRows={setRows}
                                            options={componentOptions}
                                            errors={errors}
                                            labor={labor}
                                            setLabor={setLabor}
                                            other={other}
                                            setOther={setOther}
                                        />
                                    </div>
                                )}
                                <PriceFields
                                    hideDate
                                    hidePurchase={composed}
                                    today={today}
                                    errors={errors}
                                />
                                <SaveBar
                                    dirty={isDirty}
                                    processing={processing}
                                    isNew={true}
                                >
                                    {t('catalog.products.form.create_submit')}
                                </SaveBar>
                            </>
                        );
                    }}
                </Form>
            </div>
        </>
    );
}
