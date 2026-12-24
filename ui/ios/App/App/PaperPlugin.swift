import Capacitor
import UIKit

/// Papers through the print window of the iPhone. Small receipt printers are reached with Bluetooth LE from the page itself (src/lib/printer.ts).
@objc(PaperPlugin)
public class PaperPlugin: CAPPlugin, CAPBridgedPlugin {
    public let identifier = "PaperPlugin"
    public let jsName = "Paper"
    public let pluginMethods: [CAPPluginMethod] = [CAPPluginMethod(name: "print", returnType: CAPPluginReturnPromise)]

    @objc func print(_ call: CAPPluginCall) {
        let name = call.getString("name") ?? "Salon"
        let wide = (call.getDouble("width") ?? 0) > (call.getDouble("height") ?? 0)
        DispatchQueue.main.async { [weak self] in
            guard let page = self?.bridge?.webView else { return call.reject("There is no page.") }
            let info = UIPrintInfo(dictionary: nil)
            info.jobName = name
            info.outputType = .general
            info.orientation = wide ? .landscape : .portrait
            let window = UIPrintInteractionController.shared
            window.printInfo = info
            window.printFormatter = page.viewPrintFormatter()
            let done: UIPrintInteractionController.CompletionHandler = { _, _, _ in call.resolve() }
            if UIDevice.current.userInterfaceIdiom == .pad {
                window.present(from: CGRect(x: page.bounds.midX, y: page.bounds.midY, width: 1, height: 1), in: page, animated: true, completionHandler: done)
            } else {
                window.present(animated: true, completionHandler: done)
            }
        }
    }
}
