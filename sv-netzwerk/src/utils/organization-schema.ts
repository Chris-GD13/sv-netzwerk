import { site } from '../data/site';

export const organizationId = `${site.url.replace(/\/$/, '')}#organization`;
export const organizationSchema = {
  '@context': 'https://schema.org',
  '@type': 'Organization',
  '@id': organizationId,
  name: site.registeredName,
  alternateName: site.legalName,
  url: site.url,
  logo: `${site.url}/apple-touch-icon.png`,
  email: site.email,
  telephone: site.phone,
  sameAs: site.sameAs,
  contactPoint: {
    '@type': 'ContactPoint',
    name: site.authorizedRepresentative.name,
    contactType: site.authorizedRepresentative.role,
    email: site.email,
    telephone: site.phone,
  },
  address: {
    '@type': 'PostalAddress',
    streetAddress: site.address[0],
    postalCode: '73432',
    addressLocality: 'Aalen',
    addressCountry: 'DE',
  },
};
