import { bootHealthCheck } from './health-check';

// The public health check is the only screen with scripted behaviour of its
// own; everything inside the CRM is Livewire. The stepper is an enhancement,
// so it boots after the document is parsed and the page is already usable
// without it.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootHealthCheck);
} else {
    bootHealthCheck();
}
