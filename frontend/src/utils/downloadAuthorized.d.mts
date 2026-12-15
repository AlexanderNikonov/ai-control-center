export interface DownloadAuthorizedOptions {
  url: string;
  filename: string;
  token: string | null;
  fetchImpl?: typeof fetch;
  browserWindow?: Window;
  documentRef?: Document;
}

export function downloadAuthorizedFile(options: DownloadAuthorizedOptions): Promise<'stream' | 'blob'>;
