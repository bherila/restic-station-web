import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router';

import { Console } from './console';

createRoot(document.getElementById('app')!).render(
    <StrictMode>
        <BrowserRouter>
            <Console />
        </BrowserRouter>
    </StrictMode>,
);
