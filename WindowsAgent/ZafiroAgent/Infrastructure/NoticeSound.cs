using System;
using System.Collections.Generic;
using System.Media;
using System.Security;
using System.Threading;
using ZafiroAgent.Localization;

namespace ZafiroAgent.Infrastructure
{
    /// <summary>
    /// Уведомления клиенту — звуком, без окна поверх игры. Остаток времени и конец сессии агент
    /// произносит голосом Windows (SAPI) на языке клиента; нет голоса этого языка — по-русски;
    /// нет и русского — звучит сигнал Windows.
    /// </summary>
    public static class NoticeSound
    {
        public enum Kind { SessionTime, SessionOver, Chat, StaffMessage }

        // Предупреждения приходят за 10, 5, 3 и 1 минуту: у каждого своя фраза (без форм числа).
        private static readonly Dictionary<int, string> TimeLeft = new()
        {
            [10] = "Осталось 10 минут",
            [5] = "Осталось 5 минут",
            [3] = "Осталось 3 минуты",
            [1] = "Осталась 1 минута"
        };

        private const string SessionOverText = "Время сессии закончилось";

        // Голоса SAPI отмечены LCID языка: русский 419, казахский 43F, английский 409 (США) или 809 (Великобритания).
        private static readonly Dictionary<string, string[]> VoiceLanguages = new()
        {
            ["ru"] = new[] { "419" },
            ["kk"] = new[] { "43F" },
            ["en"] = new[] { "409", "809" }
        };

        private const int SpeakXml = 8; // SVSFIsXML: голос выбирается разметкой <voice>, без смены свойства Voice

        public static void Play(Kind kind)
        {
            try
            {
                (kind switch
                {
                    Kind.SessionOver => SystemSounds.Hand,
                    Kind.SessionTime => SystemSounds.Exclamation,
                    _ => SystemSounds.Asterisk
                }).Play();
            }
            catch (Exception ex)
            {
                Services.SafeLog.Write("[Notice] sound failed: " + ex.GetType().Name);
            }
        }

        /// <summary>«Осталось 5 минут»: за 10, 5, 3 и 1 минуту до конца сессии.</summary>
        public static void SayTimeLeft(int minutes)
        {
            if (TimeLeft.TryGetValue(minutes, out var key)) Say(key, Kind.SessionTime);
            else Play(Kind.SessionTime);
        }

        public static void SaySessionOver() => Say(SessionOverText, Kind.SessionOver);

        /// <summary>Фраза (русский текст — ключ перевода) голосом; SAPI работает в своём STA-потоке.</summary>
        private static void Say(string key, Kind fallback)
        {
            var locale = L.Current;
            var text = L.T(key);
            var thread = new Thread(() =>
            {
                try
                {
                    object speaker = Activator.CreateInstance(Type.GetTypeFromProgID("SAPI.SpVoice") ?? throw new InvalidOperationException("SAPI is not installed"))!;
                    string? language = VoiceLanguage(speaker, locale);
                    string? russian = language is null && locale != "ru" ? VoiceLanguage(speaker, "ru") : null;
                    if (language is not null) Speak(speaker, language, text);
                    else if (russian is not null) Speak(speaker, russian, key);
                    else
                    {
                        Services.SafeLog.Write("[Notice] no voice for " + locale + ": sound only");
                        Play(fallback);
                    }
                }
                catch (Exception ex)
                {
                    Services.SafeLog.Write("[Notice] speech failed: " + ex.GetType().Name);
                    Play(fallback);
                }
            })
            { IsBackground = true, Name = "Zafiro voice notice" };
            thread.SetApartmentState(ApartmentState.STA);
            thread.Start();
        }

        /// <summary>LCID, под которым на ПК есть голос этого языка; null — голоса нет.</summary>
        private static string? VoiceLanguage(object voice, string locale)
        {
            if (!VoiceLanguages.TryGetValue(locale, out var lcids)) return null;
            dynamic speaker = voice;
            foreach (var lcid in lcids)
                if ((int)speaker.GetVoices("Language=" + lcid, "").Count > 0) return lcid;
            return null;
        }

        private static void Speak(object voice, string lcid, string text) =>
            ((dynamic)voice).Speak("<voice required=\"Language=" + lcid + "\">" + SecurityElement.Escape(text) + "</voice>", SpeakXml);
    }
}
