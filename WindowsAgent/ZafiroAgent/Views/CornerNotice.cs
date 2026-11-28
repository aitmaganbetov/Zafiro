using System;
using System.Collections.Generic;
using System.Media;
using System.Windows;
using System.Windows.Controls;
using System.Windows.Media;
using System.Windows.Threading;

namespace ZafiroAgent.Views
{
    /// <summary>
    /// Уведомления в правом верхнем углу экрана поверх игр и окна входа: время сессии, сообщения
    /// из чата и с карты клуба. Поверх игры в эксклюзивном полноэкранном режиме — только звук. Окно без фокуса — игра не сворачивается; звук Windows. Несколько
    /// уведомлений стоят друг под другом; новое того же вида заменяет прежнее. Закрываются щелчком
    /// или сами.
    /// </summary>
    public sealed class CornerNotice : Window
    {
        public enum Kind { SessionTime, SessionOver, Chat, StaffMessage }

        private const double EdgeMargin = 24;
        private const double Gap = 12;
        private static readonly List<CornerNotice> Open = new();
        private static double _reservedTop;

        private readonly Kind _kind;
        private readonly DispatcherTimer _closeTimer;

        /// <summary>Место сверху занято (таймер гостевой сессии): уведомления встают ниже.</summary>
        public static double ReservedTop
        {
            get => _reservedTop;
            set
            {
                _reservedTop = Math.Max(0, value);
                Layout();
            }
        }

        public static void Show(Kind kind, string? title, string text)
        {
            // Игра «На весь экран»: окна поверх неё не видно, и оно может свернуть игру — только звук.
            if (Infrastructure.FullScreenGame.Running())
            {
                Services.SafeLog.Write("[Notice] " + kind + ": full-screen game, sound only");
                PlaySound(kind);
                return;
            }

            foreach (var same in Open.ToArray())
                if (same._kind == kind) same.Close();

            var notice = new CornerNotice(kind, title, text);
            Open.Add(notice);
            notice.Show();
            PlaySound(kind);
        }

        private static void PlaySound(Kind kind)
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

        private static void Layout()
        {
            var area = SystemParameters.WorkArea;
            var top = area.Top + EdgeMargin + _reservedTop;
            foreach (var notice in Open)
            {
                if (!notice.IsLoaded) continue;
                notice.Left = area.Right - notice.ActualWidth - EdgeMargin;
                notice.Top = top;
                top += notice.ActualHeight + Gap;
            }
        }

        private CornerNotice(Kind kind, string? title, string text)
        {
            _kind = kind;
            WindowStyle = WindowStyle.None;
            AllowsTransparency = true;
            Background = Brushes.Transparent;
            ResizeMode = ResizeMode.NoResize;
            SizeToContent = SizeToContent.WidthAndHeight;
            Topmost = true;
            ShowInTaskbar = false;
            ShowActivated = false;
            Focusable = false;

            var accent = kind switch
            {
                Kind.SessionOver => Color.FromRgb(0xD9, 0x00, 0x58),
                Kind.SessionTime => Color.FromRgb(0x75, 0x54, 0xC8),
                Kind.Chat => Color.FromRgb(0x16, 0xA3, 0x4A),
                _ => Color.FromRgb(0x0E, 0x74, 0x90)
            };
            var content = new StackPanel();
            if (!string.IsNullOrWhiteSpace(title))
            {
                content.Children.Add(new TextBlock
                {
                    Text = title,
                    Foreground = new SolidColorBrush(Color.FromRgb(0xC4, 0xB5, 0xFD)),
                    FontFamily = new FontFamily("Segoe UI"),
                    FontSize = 14,
                    FontWeight = FontWeights.SemiBold,
                    MaxWidth = 440,
                    TextTrimming = TextTrimming.CharacterEllipsis,
                    Margin = new Thickness(0, 0, 0, 6)
                });
            }
            content.Children.Add(new TextBlock
            {
                Text = text,
                Foreground = Brushes.White,
                FontFamily = new FontFamily("Segoe UI"),
                FontSize = 20,
                FontWeight = FontWeights.SemiBold,
                MaxWidth = 440,
                TextWrapping = TextWrapping.Wrap
            });
            Content = new Border
            {
                Background = new SolidColorBrush(Color.FromArgb(0xEE, 0x1B, 0x19, 0x25)),
                BorderBrush = new SolidColorBrush(accent),
                BorderThickness = new Thickness(2),
                CornerRadius = new CornerRadius(12),
                Padding = new Thickness(22, 16, 22, 16),
                Child = content
            };

            Loaded += (_, _) => Layout();
            MouseLeftButtonUp += (_, _) => Close();
            _closeTimer = new DispatcherTimer
            {
                Interval = TimeSpan.FromSeconds(kind switch { Kind.SessionTime => 7, Kind.SessionOver => 10, Kind.Chat => 15, _ => 30 })
            };
            _closeTimer.Tick += (_, _) => Close();
            _closeTimer.Start();
            Closed += (_, _) =>
            {
                _closeTimer.Stop();
                Open.Remove(this);
                Layout();
            };
        }
    }
}
