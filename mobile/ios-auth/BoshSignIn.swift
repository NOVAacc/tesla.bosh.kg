// BEGIN BOSH SIGN IN
import AuthenticationServices

final class BoshBridgeViewController: CAPBridgeViewController {
    override func capacitorDidLoad() {
        super.capacitorDidLoad()
        bridge?.registerPluginInstance(BoshSignInPlugin())
    }
}

@objc(BoshSignInPlugin)
final class BoshSignInPlugin: CAPPlugin, CAPBridgedPlugin, ASWebAuthenticationPresentationContextProviding {
    let identifier = "BoshSignInPlugin"
    let jsName = "BoshSignIn"
    let pluginMethods: [CAPPluginMethod] = [CAPPluginMethod(name: "open", returnType: CAPPluginReturnPromise)]
    private var session: ASWebAuthenticationSession?
    private let callbackScheme = "kg.bosh.tesla.auth"

    @objc func open(_ call: CAPPluginCall) {
        guard let token = call.getString("token"),
              token.range(of: "^[a-f0-9]{64}$", options: .regularExpression) != nil,
              let provider = call.getString("provider"), ["apple", "google"].contains(provider),
              let url = URL(string: "https://tesla.bosh.kg/drive-confirm#ios:" + provider + ":" + token) else {
            call.reject("Invalid sign-in request")
            return
        }

        DispatchQueue.main.async {
            guard self.session == nil, self.bridge?.viewController?.view.window != nil else {
                call.reject("Sign-in window unavailable")
                return
            }
            let session = ASWebAuthenticationSession(url: url, callbackURLScheme: self.callbackScheme) { callback, error in
                DispatchQueue.main.async {
                    self.session = nil
                    if (error as? ASWebAuthenticationSessionError)?.code == .canceledLogin {
                        call.resolve(["cancelled": true])
                    } else if callback?.absoluteString == self.callbackScheme + "://complete" {
                        call.resolve(["cancelled": false])
                    } else {
                        call.reject("Sign-in did not complete")
                    }
                }
            }
            session.presentationContextProvider = self
            session.prefersEphemeralWebBrowserSession = true
            self.session = session
            if !session.start() {
                self.session = nil
                call.reject("Could not open sign-in window")
            }
        }
    }

    func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor {
        bridge?.viewController?.view.window ?? ASPresentationAnchor(frame: .zero)
    }
}
// END BOSH SIGN IN
