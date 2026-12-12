import ru from '../../content/public-pages.json'
import en from '../../content/public-pages.en.json'
import ui from '../../content/public-ui.json'
import { localized } from '../locale'

export const pages = localized({ ru, en })
export const navigationText = localized(ui)
