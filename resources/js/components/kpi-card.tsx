import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/** بطاقة رقمٍ واحد بعنوانٍ وأيقونة — لوحة التحكم وشاشة المنتجات (تاسك 270). */
export function KpiCard({ icon, label, value, valueClass }: { icon: React.ReactNode; label: string; value: string; valueClass?: string }) {
    return (
        <Card>
            <CardHeader className="pb-2">
                <CardTitle className="text-muted-foreground flex items-center gap-2 text-sm font-medium">
                    {icon} {label}
                </CardTitle>
            </CardHeader>
            <CardContent>
                <p className={`text-2xl font-bold ${valueClass ?? ''}`}>{value}</p>
            </CardContent>
        </Card>
    );
}
