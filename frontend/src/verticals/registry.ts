import { BusinessVertical } from '../types';
import { VerticalConfig } from './types';
import { restaurantConfig } from './restaurant/config';
import { salonConfig } from './salon/config';
import { ecommerceConfig } from './ecommerce/config';
import { clinicConfig } from './clinic/config';
import { agencyConfig } from './agency/config';
import { otherConfig } from './other/config';

export const verticalRegistry: Record<BusinessVertical, VerticalConfig> = {
  restaurant: restaurantConfig,
  salon: salonConfig,
  ecommerce: ecommerceConfig,
  clinic: clinicConfig,
  agency: agencyConfig,
  other: otherConfig,
};

export function getVerticalConfig(vertical: BusinessVertical): VerticalConfig {
  return verticalRegistry[vertical] || restaurantConfig;
}
