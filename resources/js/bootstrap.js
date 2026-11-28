import axios from 'axios';
import { installReadOnlyRetry } from './readOnlyRetry';
import { installStaleAssetReload } from './staleAssetReload';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Writes rejected while a deploy has the site read-only (503 + Retry-After) are sent again once it is over.
installReadOnlyRetry(window.axios);

// A tab left open across a deploy asks for hashed chunks that no longer exist: reload to get the new build.
installStaleAssetReload();
