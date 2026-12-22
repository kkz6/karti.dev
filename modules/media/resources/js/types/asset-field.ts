import { MediaAsset, MediaUpload } from './media';

export interface AssetFieldConfig {
    container?: string;
    folder?: string;
    max_files?: number;
    restrict?: boolean;
    mode?: 'grid' | 'list';
    canEdit?: boolean;
    accept?: string; // File type restrictions
    maxFileSize?: number; // In bytes
}

export type AssetUpload = MediaUpload;

export type DisplayMode = 'grid' | 'list';

export interface AssetFieldProps<T = string> {
    name: string;
    data: (MediaAsset | string | number | { id: string | number })[];
    config: AssetFieldConfig;
    required?: boolean;
    readOnly?: boolean;
    onChange: (assets: T[]) => void;
    onError?: (error: string) => void;
}
