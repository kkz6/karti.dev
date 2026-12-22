import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

export function PageTransition({ children }: { children: ReactNode }) {
    const { url } = usePage();

    return (
        <div key={url} className="motion-safe:animate-in motion-safe:fade-in motion-safe:slide-in-from-bottom-2 motion-safe:duration-[450ms]">
            {children}
        </div>
    );
}
